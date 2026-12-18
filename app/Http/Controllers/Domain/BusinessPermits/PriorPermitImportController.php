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

    private const MATCH_SESSION_KEY = 'prior-permit-customer-match-review';

    public function show(): View
    {
        $this->requireDevelopment();

        return $this->page();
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
                    'customer_email' => 'nullable|email|max:255',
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
                $row['customer_id'] = $customer?->id;
                $row['customer_name'] = $customer ? trim($customer->first_name.' '.$customer->last_name) : null;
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

        return $this->page(compact('rows', 'token'));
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
                    if ($row['customer_id'] !== null) {
                        $customer = $this->matchedCustomer($row['customer_email'], lock: true);
                        $this->check($customer && $customer->id === $row['customer_id'], 'A matched account changed. Review the CSV again.');
                    }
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
                        'register_email' => $row['customer_email'] ?: null,
                        'imported_by' => $review['actor'],
                        'imported_at' => now(),
                        'matched_by' => $row['customer_id'] === null ? null : $review['actor'],
                        'matched_at' => $row['customer_id'] === null ? null : now(),
                    ]);
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            $this->check(false, 'A permit number is already on file. Review the CSV again.');
        }

        $pending = count(array_filter($review['rows'], fn ($row) => $row['customer_id'] === null));

        return redirect()->route('admin.permit-commissioning.prior-permits.show')
            ->with('status', 'Prior permits imported: '.count($review['rows']).'. Pending matches: '.$pending.'.');
    }

    public function previewMatch(Request $request, int $prior): View
    {
        $this->requireDevelopment();
        $request->session()->forget(self::MATCH_SESSION_KEY);
        $permit = DB::table('permit_prior_imports')->whereNull('customer_id')->find($prior);
        abort_unless($permit, 404);

        $email = $request->validate(['customer_email' => 'required|email|max:255'])['customer_email'];
        $customer = $this->matchedCustomer($email);
        $this->check($customer !== null, 'Enter the email of one active, verified customer account.');
        $matchToken = bin2hex(random_bytes(32));
        $request->session()->put(self::MATCH_SESSION_KEY, [
            'token' => $matchToken, 'actor' => (int) auth('admin')->id(), 'prior' => $prior,
            'expires' => now()->addMinutes(15)->timestamp, 'customer_id' => $customer->id, 'email' => $email,
        ]);

        return $this->page(['matchPermit' => $permit, 'matchCustomer' => $customer, 'matchToken' => $matchToken]);
    }

    public function approveMatch(Request $request, int $prior): RedirectResponse
    {
        $this->requireDevelopment();
        $input = $request->validate(['token' => 'required|string|size:64', 'confirmed' => 'accepted']);
        $review = $request->session()->get(self::MATCH_SESSION_KEY);
        $this->check($review && $review['prior'] === $prior && $review['actor'] === (int) auth('admin')->id()
            && $review['expires'] > now()->timestamp && hash_equals($review['token'], $input['token']), 'Review the customer match again before approving.');

        $matched = DB::transaction(function () use ($prior, $review) {
            $permit = DB::table('permit_prior_imports')->lockForUpdate()->find($prior);
            abort_unless($permit, 404);
            if ($permit->customer_id !== null) {
                $this->check($permit->customer_id === $review['customer_id'], 'This permit is already linked to a different customer.');

                return false;
            }

            $customer = $this->matchedCustomer($review['email'], lock: true);
            $this->check($customer && $customer->id === $review['customer_id'], 'The customer account changed. Review the match again.');
            DB::table('permit_prior_imports')->where('id', $prior)->update([
                'customer_id' => $customer->id, 'matched_by' => $review['actor'], 'matched_at' => now(),
            ]);

            return true;
        }, attempts: 3);

        return redirect()->route('admin.permit-commissioning.prior-permits.show')
            ->with('status', $matched ? 'Customer match approved.' : 'This customer match was already approved.');
    }

    private function page(array $data = []): View
    {
        return view('business-permits.prior-permit-import', $data + [
            'columns' => self::COLUMNS,
            'pendingPermits' => DB::table('permit_prior_imports')->whereNull('customer_id')->oldest('id')
                ->paginate(20)->withPath(route('admin.permit-commissioning.prior-permits.show')),
            'recentMatches' => DB::table('permit_prior_imports as permits')
                ->leftJoin('admins as importer', 'importer.id', '=', 'permits.imported_by')
                ->leftJoin('admins as reviewer', 'reviewer.id', '=', 'permits.matched_by')
                ->whereNotNull('permits.matched_at')->latest('permits.matched_at')->orderByDesc('permits.id')->limit(20)
                ->get(['permits.permit_number', 'permits.imported_by', 'permits.matched_by', 'permits.matched_at',
                    'importer.name as importer_name', 'reviewer.name as reviewer_name']),
        ]);
    }

    private function matchedCustomer(string $email, bool $lock = false): ?object
    {
        $matches = DB::table('customers')->where('email', $email)->where('status', true)->where('is_verified', true)
            ->when($lock, fn ($query) => $query->lockForUpdate())->limit(2)->get(['id', 'email', 'first_name', 'last_name']);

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
