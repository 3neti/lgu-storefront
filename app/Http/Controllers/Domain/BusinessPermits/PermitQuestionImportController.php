<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\PermitQuestionPreview;
use App\Domain\BusinessPermits\PermitQuestionWorkbook;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PermitQuestionImportController
{
    public function show(): View
    {
        return view('business-permits.question-import');
    }

    public function preview(Request $request, PermitQuestionWorkbook $workbook, PermitQuestionPreview $preview): View
    {
        $data = $request->validate(['workbook' => 'required|file|mimes:xlsx|max:2048']);
        $sheets = $workbook->read($data['workbook']->getPathname());
        $results = $preview->resolve($sheets['Questions'], $sheets['Question assignments']);

        return view('business-permits.question-import', compact('results'));
    }
}
