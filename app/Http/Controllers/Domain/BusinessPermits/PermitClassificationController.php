<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitClassificationImport;
use App\Domain\BusinessPermits\PermitQuestionWorkbook;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PermitClassificationController
{
    private const ROUTE = 'admin.permit-classifications.index';

    private const REVIEW = 'permit-classification-import-review';

    public function index(): View
    {
        return $this->page();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:80', PermitClassificationImport::CODE, 'unique:permit_classifications,code'],
            'name' => PermitClassificationImport::NAME_RULES,
        ]);
        try {
            DB::table('permit_classifications')->insert($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'This classification code already exists.']);
        }

        return redirect()->route(self::ROUTE)->with('status', 'Classification created.');
    }

    public function update(Request $request, string $code): RedirectResponse
    {
        $data = $request->validate(['name' => PermitClassificationImport::NAME_RULES]);
        $this->record($code)->update($data);

        return redirect()->route(self::ROUTE)->with('status', 'Classification name updated.');
    }

    public function retire(string $code): RedirectResponse
    {
        $this->record($code)->whereNull('retired_at')->update(['retired_at' => now()]);

        return redirect()->route(self::ROUTE)->with('status', 'Classification retired for new applications.');
    }

    public function template(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $workbook = new Spreadsheet;
            $sheet = $workbook->getActiveSheet();
            $sheet->setTitle(PermitClassificationImport::SHEET);
            $sheet->fromArray(PermitClassificationImport::HEADERS);
            $sheet->getStyle('A1:C1')->getFont()->setBold(true);
            $sheet->getColumnDimension('A')->setWidth(36);
            $sheet->getColumnDimension('B')->setWidth(52);
            $sheet->getColumnDimension('C')->setWidth(18);
            $sheet->freezePane('A2');
            (new Xlsx($workbook))->save('php://output');
        }, 'lines-of-business-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function preview(Request $request, PermitClassificationImport $import, PermitQuestionWorkbook $workbook): View
    {
        $request->session()->forget(self::REVIEW);
        $data = $request->validate(['workbook' => 'required|file|mimes:xlsx|max:2048']);
        $review = $import->preview($data['workbook']->getPathname(), $workbook);
        $token = bin2hex(random_bytes(32));
        $request->session()->put(self::REVIEW, [
            'actor' => auth('admin')->id(), 'token' => $token, 'review' => $review, 'expires' => now()->addMinutes(15)->timestamp,
        ]);

        return $this->page(compact('review', 'token'));
    }

    public function import(Request $request, PermitClassificationImport $import): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64']);
        $pending = $request->session()->pull(self::REVIEW);
        if (! $pending || $pending['actor'] !== auth('admin')->id() || $pending['expires'] <= now()->timestamp
            || ! hash_equals($pending['token'], $data['token'])) {
            throw ValidationException::withMessages(['workbook' => 'Preview the workbook before importing it.']);
        }
        $import->apply($pending['review']);

        return redirect()->route(self::ROUTE)->with('status', 'Reviewed classifications imported.');
    }

    private function record(string $code): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('permit_classifications')->where('code', $code);
        abort_unless($query->exists(), 404);

        return $query;
    }

    private function page(array $data = []): View
    {
        return view('business-permits.classifications', $data + [
            'classifications' => DB::table('permit_classifications')->orderBy('name')->orderBy('code')->paginate(25),
        ]);
    }
}
