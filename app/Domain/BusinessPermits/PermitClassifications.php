<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermitClassifications
{
    public function names(): array
    {
        return DB::table('permit_classifications')->orderBy('name')->pluck('name', 'code')->all();
    }

    public function questions(array $definitions, array $selection): array
    {
        $questions = [];
        foreach ($selection as $code => $name) {
            foreach ($definitions[$code]['questions'] ?? [] as $key => $question) {
                $shared = $question['scope'] === 'application';
                $answer = $shared ? $key : $code.'_'.$key;
                if (isset($questions[$answer])) {
                    $previous = $questions[$answer];
                    if (array_diff_key($previous, array_flip(['required', 'source'])) != array_diff_key($question, array_flip(['required', 'source']))) {
                        throw ValidationException::withMessages(['classifications' => 'The selected activities have conflicting shared questions. Contact the permitting office.']);
                    }
                    $questions[$answer]['required'] = $previous['required'] || $question['required'];

                    continue;
                }
                if (! $shared) {
                    $question['label'] .= ' · '.$name;
                }
                $questions[$answer] = $question;
            }
        }

        return $questions;
    }
}
