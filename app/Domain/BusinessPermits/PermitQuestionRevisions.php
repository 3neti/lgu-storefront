<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\FPC\Concerns\ForgetsPages;

class PermitQuestionRevisions
{
    use ForgetsPages;

    public function __construct(private PermitQuestionPreview $preview) {}

    public function save(string $name, array $sheets, int $actor): int
    {
        $questions = $this->encode($this->resolve($sheets));

        return DB::table('permit_question_revisions')->insertGetId([
            'name' => $name, 'workbook_values' => $this->encode($sheets), 'questions' => $questions,
            'fingerprint' => hash('sha256', $questions), 'created_by' => $actor, 'created_at' => now(),
        ]);
    }

    public function resolve(array $sheets): array
    {
        return $this->preview->resolve($sheets['Questions'], $sheets['Question assignments']);
    }

    public function read(object $revision): array
    {
        if (! hash_equals($revision->fingerprint, hash('sha256', $revision->questions))) {
            throw ValidationException::withMessages(['revision' => 'The stored question revision did not pass its integrity check.']);
        }

        return json_decode($revision->questions, true, flags: JSON_THROW_ON_ERROR);
    }

    public function publish(int $id, string $reviewedHash, int $actor): void
    {
        DB::transaction(function () use ($id, $reviewedHash, $actor) {
            $revision = DB::table('permit_question_revisions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($revision, 404);
            if (! hash_equals($revision->fingerprint, $reviewedHash)) {
                throw ValidationException::withMessages(['revision' => 'Review the current question revision before publishing.']);
            }
            $this->validateAgainstCatalogue($revision);

            if ($revision->published_at === null) {
                DB::table('permit_question_revisions')->where('id', $id)
                    ->update(['published_by' => $actor, 'published_at' => now()]);
            }
        });
    }

    public function select(int $id): void
    {
        $paths = DB::transaction(function () use ($id) {
            $revision = DB::table('permit_question_revisions')->whereNotNull('published_at')->find($id);
            if (! $revision) {
                throw ValidationException::withMessages(['revision' => 'Publish the question revision before using it on the storefront.']);
            }
            $this->validateAgainstCatalogue($revision);
            DB::table('permit_commissioning_settings')->insertOrIgnore(['id' => 1]);
            $settings = DB::table('permit_commissioning_settings')->where('id', 1);
            $previousId = $settings->lockForUpdate()->value('question_revision_id');
            $previous = $previousId ? DB::table('permit_question_revisions')->find($previousId) : null;
            $skus = array_keys(($previous ? $this->read($previous) : []) + $this->read($revision));
            $settings->update(['question_revision_id' => $id]);

            return DB::table('product_flat')->whereIn('sku', $skus)->pluck('url_key')->all();
        });

        $this->forgetPages($paths);
    }

    public function selected(): ?object
    {
        return DB::table('permit_commissioning_settings as settings')
            ->join('permit_question_revisions as revisions', 'revisions.id', '=', 'settings.question_revision_id')
            ->where('settings.id', 1)->whereNotNull('revisions.published_at')->first(['revisions.id', 'revisions.fingerprint', 'revisions.questions']);
    }

    public function forSku(string $sku): array
    {
        return $this->selectionForSku($sku)['questions'] ?? [];
    }

    public function selectionForSku(string $sku): ?array
    {
        $active = $this->selected();

        $questions = $active ? ($this->read($active)[$sku]['questions'] ?? []) : [];

        return $questions ? ['id' => (int) $active->id, 'questions' => $questions] : null;
    }

    private function validateAgainstCatalogue(object $revision): void
    {
        $expected = $this->read($revision);
        $current = $this->resolve(json_decode($revision->workbook_values, true, flags: JSON_THROW_ON_ERROR));
        // Catalogue names are display text. Compare the reviewed questions and category assignments.
        if (array_map(fn ($sku) => array_diff_key($sku, ['name' => true]), $expected)
            !== array_map(fn ($sku) => array_diff_key($sku, ['name' => true]), $current)) {
            throw ValidationException::withMessages(['revision' => 'The workbook no longer matches the reviewed question set. Import it again.']);
        }
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
