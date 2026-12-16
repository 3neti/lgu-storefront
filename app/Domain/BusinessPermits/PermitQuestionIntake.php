<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PermitQuestionIntake
{
    public const SESSION_KEY = 'permit_question_intake';

    public function capture(string $sku, int $revision, array $answers, PermitQuestionRevisions $revisions): array
    {
        $selection = $revisions->selectionForSku($sku);
        if (! $selection || $selection['id'] !== $revision) {
            throw ValidationException::withMessages(['revision' => 'The application questions have changed. Reload the product page and review them again.']);
        }
        abort_unless($this->product($sku), 404);
        return ['sku' => $sku, 'revision' => $revision, 'answers' => $this->validateAnswers($selection['questions'], $answers)];
    }

    public function validateAnswers(array $questions, array $answers): array
    {
        $rules = ['answers' => ['present', 'array:'.implode(',', array_keys($questions))]];
        $labels = [];
        foreach ($questions as $key => $question) {
            $path = 'answers.'.$key;
            $labels[$path] = $question['label'];
            $type = match ($question['type']) {
                'integer' => ['integer', 'numeric'],
                'decimal' => ['numeric', 'decimal:0,'.$question['precision']],
                'boolean' => [Rule::in(['yes', 'no'])],
                'choice' => [Rule::in($question['choices'])],
            };
            if (in_array($question['type'], ['integer', 'decimal'], true)) {
                foreach (['minimum' => 'min', 'maximum' => 'max'] as $bound => $rule) {
                    if ($question[$bound] !== null) {
                        $type[] = $rule.':'.$question[$bound];
                    }
                }
            }
            $rules[$path] = [$question['required'] ? 'required' : 'nullable', 'string', 'max:250', ...$type];
            if (($answers[$key] ?? null) === '') {
                $answers[$key] = null;
            }
        }

        return Validator::make(compact('answers'), $rules, [], $labels)->validate()['answers'];
    }

    public function claim(array $pending, int $customerId): void
    {
        DB::transaction(function () use ($pending, $customerId) {
            DB::table('customers')->where('id', $customerId)->lockForUpdate()->first();
            if (BusinessPermitApplication::where('question_intake_id', $pending['id'])->exists()) {
                return;
            }
            $selection = $pending['classification_selection'] ?? null;
            $register = app(PermitClassifications::class);
            $active = $selection ? $register->names(activeOnly: true) : [];
            if ($selection && array_diff_key($selection, $active)) {
                throw ValidationException::withMessages(['configuration' => 'A selected activity has been retired. Start a new application and choose an available activity.']);
            }
            $name = $selection
                ? ($active[$pending['sku']] ?? null)
                : $this->product($pending['sku'])?->name;
            if ($name === null || $pending['channel'] !== core()->getCurrentChannel()->code) {
                throw ValidationException::withMessages(['configuration' => 'This permit service is unavailable. Choose a classification from the catalogue.']);
            }

            $application = new BusinessPermitApplication;
            $application->forceFill([
                'customer_id' => $customerId, 'fee_sku' => $pending['sku'], 'fee_name' => $selection[$pending['sku']] ?? $name,
                'classification_selection' => $selection,
                'question_intake_id' => $pending['id'], 'question_revision_id' => $pending['revision'],
                'question_answers' => $pending['answers'],
            ])->save();
        });
    }

    private function product(string $sku): ?object
    {
        if (app(PermitClassifications::class)->retired($sku)) {
            return null;
        }

        return DB::table('product_flat')->where('sku', $sku)->where('sku', 'like', 'MAYOR-%')
            ->where('channel', core()->getCurrentChannel()->code)->where('locale', app()->getLocale())
            ->where('status', 1)->where('visible_individually', 1)->first();
    }
}
