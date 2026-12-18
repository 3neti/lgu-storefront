<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitClassifications;
use App\Domain\BusinessPermits\PilotActivation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class PriorPermitImportController
{
    private const COLUMNS = [
        'permit_number', 'customer_email', 'source_reference', 'issued_on', 'valid_until',
        'business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number', 'activities',
    ];

    private const SESSION_KEY = 'prior-permit-import-review';

    public function show(): View
    {
        $this->requireDevelopment();

        return view('business-permits.prior-permit-import', ['columns' => self::COLUMNS]);
    }

    public function preview(Request $request, PermitClassifications $classifications): View
    {
        $this->requireDevelopment();
        $request->session()->forget(self::SESSION_KEY);
        $file = $request->validate(['permits' => 'required|file|max:128'])['permits'];
        $stream = fopen($file->getRealPath(), 'rb');
        $rows = [];
        $numbers = [];
        $names = $classifications->names();

        try {
            $header = fgetcsv($stream, escape: '');
            if ($header) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            }
            $this->check($header === self::COLUMNS, 'Use the CSV header shown below, in the same order.');
            for ($line = 2; ($values = fgetcsv($stream, escape: '')) !== false; $line++) {
                if ($values === [null]) {
                    continue;
                }
                $this->check(count($rows) < 50, 'Import up to 50 permits at a time.');
                $this->check(count($values) === count(self::COLUMNS), "Row {$line} has the wrong number of columns.");
                $this->check(mb_check_encoding($values, 'UTF-8'), "Row {$line} must use UTF-8 text.");
                $row = array_combine(self::COLUMNS, array_map('trim', $values));
                $validator = Validator::make($row, [
                    'permit_number' => 'required|string|max:100',
                    'customer_email' => 'required|email|max:255',
                    'source_reference' => 'required|string|max:160',
                    'issued_on' => 'required|date_format:Y-m-d|before_or_equal:today',
                    'valid_until' => 'required|date_format:Y-m-d|after_or_equal:issued_on',
                    'business_name' => 'required|string|max:255',
                    'owner_name' => 'required|string|max:255',
                    'business_address' => 'required|string|max:255',
                    'nature_of_business' => 'required|string|max:255',
                    'contact_number' => 'required|string|max:50',
                    'activities' => 'required|string|max:4000',
                ]);
                $this->check(! $validator->fails(), "Row {$line}. ".$validator->errors()->first());
                $key = mb_strtolower($row['permit_number']);
                $this->check(! isset($numbers[$key]), "Row {$line} repeats permit {$row['permit_number']}.");
                $numbers[$key] = true;
                $codes = array_map('trim', explode('|', $row['activities']));
                $this->check(count($codes) === count(array_unique($codes)) && ! array_diff($codes, array_keys($names)), "Row {$line} must list distinct classification codes from Lines of Business.");
                $row['activities'] = array_replace(array_flip($codes), array_intersect_key($names, array_flip($codes)));
                $customer = $this->matchedCustomer($row['customer_email']);
                $this->check($customer !== null, "Row {$line} needs one active, verified customer account matching the email.");
                $row['customer_id'] = $customer->id;
                $row['customer_name'] = trim($customer->first_name.' '.$customer->last_name);
                $this->check($this->availableNumber($row['permit_number']), "Row {$line} uses a permit number already on file.");
                $rows[] = $row;
            }
        } finally {
            fclose($stream);
        }

        $this->check($rows !== [], 'Add at least one prior permit.');
        $token = bin2hex(random_bytes(32));
        $request->session()->put(self::SESSION_KEY, [
            'token' => $token, 'actor' => (int) auth('admin')->id(),
            'expires' => now()->addMinutes(15)->timestamp, 'rows' => $rows,
        ]);

        return view('business-permits.prior-permit-import', ['columns' => self::COLUMNS, 'rows' => $rows, 'token' => $token]);
    }

    public function apply(Request $request): RedirectResponse
    {
        $this->requireDevelopment();
        $input = $request->validate(['token' => 'required|string|size:64', 'confirmed' => 'accepted']);
        $review = $request->session()->pull(self::SESSION_KEY);
        $this->check($review && $review['actor'] === (int) auth('admin')->id() && $review['expires'] > now()->timestamp
            && hash_equals($review['token'], $input['token']), 'Preview the CSV again before importing.');

        try {
            DB::transaction(function () use ($review) {
                foreach ($review['rows'] as $row) {
                    $customer = $this->matchedCustomer($row['customer_email'], lock: true);
                    $this->check($customer && $customer->id === $row['customer_id'], 'A matched account changed. Review the CSV again.');
                    $this->check($this->availableNumber($row['permit_number']), 'A permit number is already on file. Review the CSV again.');
                    DB::table('permit_prior_imports')->insert(array_intersect_key($row, array_flip([
                        'permit_number', 'customer_id', 'source_reference', 'issued_on', 'valid_until',
                    ])) + [
                        'details' => json_encode(array_intersect_key($row, array_flip(['business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number'])), JSON_THROW_ON_ERROR),
                        'activities' => json_encode(array_map(
                            fn ($code, $name) => compact('code', 'name'),
                            array_keys($row['activities']),
                            array_values($row['activities']),
                        ), JSON_THROW_ON_ERROR),
                        'imported_by' => $review['actor'],
                        'imported_at' => now(),
                    ]);
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            $this->check(false, 'A permit number is already on file. Review the CSV again.');
        }

        return redirect()->route('admin.permit-commissioning.prior-permits.show')
            ->with('status', 'Imported '.count($review['rows']).' prior permit records.');
    }

    private function matchedCustomer(string $email, bool $lock = false): ?object
    {
        $matches = DB::table('customers')->where('email', $email)->where('status', true)->where('is_verified', true)
            ->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get(['id', 'first_name', 'last_name']);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function availableNumber(string $number): bool
    {
        return ! DB::table('permit_prior_imports')->where('permit_number', $number)->exists()
            && ! DB::table('business_permit_issuances')->where('permit_number', $number)->exists();
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['permits' => $message]);
        }
    }

    private function requireDevelopment(): void
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        abort_if(app(PilotActivation::class)->current(), 409);
    }
}
