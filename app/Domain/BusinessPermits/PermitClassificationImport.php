<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PermitClassificationImport
{
    public const SHEET = 'Lines of Business';

    public const HEADERS = ['code', 'name', 'status'];

    public const CODE = 'regex:/\A[A-Z][A-Z0-9]*(?:-[A-Z0-9]+)*\z/';

    public const NAME_RULES = ['required', 'string', 'max:120'];

    public function preview(string $path, PermitQuestionWorkbook $workbook): array
    {
        $rows = $workbook->readSheets($path, [self::SHEET => self::HEADERS])[self::SHEET];
        $rules = [
            '*.code' => ['required', 'string', 'max:80', self::CODE, 'distinct:strict'],
            '*.name' => self::NAME_RULES,
            '*.status' => ['required', 'in:active,retired'],
        ];
        $validator = Validator::make($rows, $rules);
        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->toArray() as $field => $messages) {
                [$row, $column] = explode('.', $field, 2);
                $errors[] = "Row {$row} ({$column}): ".$messages[0];
            }
            throw ValidationException::withMessages(['workbook' => $errors]);
        }

        return $this->plan($validator->validated());
    }

    public function apply(array $review): void
    {
        try {
            DB::transaction(function () use ($review) {
                $rows = array_column($review, 'row');
                DB::table('permit_classifications')->whereIn('code', array_column($rows, 'code'))->orderBy('code')->lockForUpdate()->get();
                if ($this->plan($rows) !== $review) {
                    throw ValidationException::withMessages(['workbook' => 'The register changed after preview. Preview the workbook again.']);
                }

                foreach ($review as $change) {
                    $row = $change['row'];
                    $values = ['name' => $row['name']];
                    if ($change['action'] === 'Create') {
                        DB::table('permit_classifications')->insert(['code' => $row['code']] + $values);
                    } elseif ($change['action'] !== 'No change') {
                        if ($change['action'] === 'Retire') {
                            $values['retired_at'] = now();
                        }
                        DB::table('permit_classifications')->where('code', $row['code'])->update($values);
                    }
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['workbook' => 'The register changed after preview. Preview the workbook again.']);
        }
    }

    private function plan(array $rows): array
    {
        $records = DB::table('permit_classifications')->whereIn('code', array_column($rows, 'code'))->get()->keyBy('code');
        $plan = [];
        foreach ($rows as $row) {
            $existing = $records->get($row['code']);
            $retiring = $row['status'] === 'retired';
            if ((! $existing && $retiring) || ($existing?->retired_at && ! $retiring)) {
                throw ValidationException::withMessages(['workbook' => $row['code'].' must already exist to be retired. Retired codes cannot be reactivated through import.']);
            }
            $plan[] = [
                'row' => $row,
                'previous' => $existing ? ['name' => $existing->name, 'retired_at' => $existing->retired_at] : null,
                'action' => match (true) {
                    ! $existing => 'Create',
                    $retiring && ! $existing->retired_at => 'Retire',
                    $existing->name !== $row['name'] => 'Update',
                    default => 'No change',
                },
            ];
        }

        return $plan;
    }
}
