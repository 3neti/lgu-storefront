<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PermitDeclaration
{
    public const DETAILS = [
        'business_name' => 'Business name',
        'owner_name' => 'Business owner or authorized representative',
        'business_address' => 'Business address',
        'nature_of_business' => 'Nature of business',
        'contact_number' => 'Contact number',
    ];

    public const WALKTHROUGH_DOCUMENTS = [
        'registration' => 'Sample business registration',
        'premises' => 'Sample proof of premises',
    ];

    public const UNDERTAKING = 'I confirm that the information in this application is true and complete to the best of my knowledge.';

    public function __construct(private PermitQuestionRevisions $revisions, private PermitQuestionIntake $intake) {}

    public function prepare(BusinessPermitApplication $application, array $input): array
    {
        abort_unless(($application->question_revision_id || $application->isRenewal()) && $application->isEditable(), 404);
        $details = Validator::make(
            $application->only(array_keys(self::DETAILS)),
            array_fill_keys(array_keys(self::DETAILS), 'required|string|max:255'),
            [],
            array_map('strtolower', self::DETAILS)
        )->validate();

        if ($application->isRenewal()) {
            $activities = $application->renewalActivities();
            $second = array_keys($activities)[1] ?? null;

            return [
                'application_id' => (int) $application->id, 'customer_id' => (int) $application->customer_id,
                'status' => $application->status->value, 'workflow_definition_hash' => $application->workflow_definition_hash,
                'details' => $details, 'sku' => $application->fee_sku, 'classification' => $application->fee_name,
                'second_business' => $second, 'second_label' => $activities[$second] ?? null,
                'premises_altered' => null, 'questions' => [], 'answers' => [], 'undertaking' => self::UNDERTAKING,
                'renewal' => app(PermitRenewals::class)->signedInputs($application),
                'previous_declaration_id' => DB::table('permit_declarations')->where('application_id', $application->id)->max('id'),
            ];
        }

        $revision = DB::table('permit_question_revisions')->find($application->question_revision_id);
        $questions = $this->questions($application, $revision);
        if (! $questions) {
            throw ValidationException::withMessages(['answers' => 'The saved application questions are unavailable.']);
        }
        $answers = $this->intake->validateAnswers($questions, $application->question_answers ?? []);
        $second = $application->classification_selection
            ? (array_keys($application->classification_selection)[1] ?? null)
            : ($input['second_business'] ?? null);
        $secondLabel = null;
        if ($second !== null) {
            $secondLabel = $second !== $application->fee_sku ? (app(FixedBusinessFees::class)->options($application->fee_sku)[$second] ?? null) : null;
            if ($secondLabel === null || (! $application->classification_selection && app(PermitClassifications::class)->retired($second))) {
                throw ValidationException::withMessages(['second_business' => 'Choose an available second line of business.']);
            }
        }
        $secondLabel = $application->classification_selection[$second] ?? $secondLabel;
        $altered = $answers['premises_altered'] ?? ($input['premises_altered'] ?? null);
        if ($altered === null && app(PermitRulePin::class)->asksAboutAlterations($application->fee_sku, (int) $application->customer_id)) {
            throw ValidationException::withMessages(['premises_altered' => 'Answer whether the premises have been altered.']);
        }

        return [
            'application_id' => (int) $application->id, 'customer_id' => (int) $application->customer_id,
            'status' => $application->status->value, 'question_revision_id' => (int) $revision->id,
            'question_fingerprint' => $revision->fingerprint, 'workflow_definition_hash' => $application->workflow_definition_hash,
            'details' => $details, 'sku' => $application->fee_sku, 'classification' => $application->fee_name,
            'second_business' => $second, 'second_label' => $secondLabel, 'premises_altered' => $altered,
            'questions' => $questions, 'answers' => $answers, 'undertaking' => self::UNDERTAKING,
        ];
    }

    public function questions(BusinessPermitApplication $application, ?object $revision): array
    {
        $definitions = $revision ? $this->revisions->read($revision) : [];

        return $application->classification_selection
            ? app(PermitClassifications::class)->questions($definitions, $application->classification_selection)
            : ($definitions[$application->fee_sku]['questions'] ?? []);
    }

    public function reviewToken(array $declaration): string
    {
        return hash_hmac('sha256', json_encode($declaration, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function record(array $declaration, array $input, array $documents = []): void
    {
        if (! hash_equals($this->reviewToken($declaration), $input['review_token'] ?? '')) {
            throw ValidationException::withMessages(['signature' => 'Review the saved application again before signing.']);
        }
        Validator::make($input, ['undertaking' => 'accepted', 'signature' => 'required|string|max:220000'])->validate();
        $signature = $input['signature'];
        $png = str_starts_with($signature, 'data:image/png;base64,') ? base64_decode(substr($signature, 22), true) : false;
        $size = $png ? @getimagesizefromstring($png) : false;
        if (! $size || $size[2] !== IMAGETYPE_PNG || $size[0] !== 600 || $size[1] !== 200 || ! $this->hasInk($png)) {
            throw ValidationException::withMessages(['signature' => 'Draw your signature in the signature pad.']);
        }

        if ($documents) {
            $declaration['supporting_documents'] = $documents;
        }

        $json = json_encode($declaration, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        DB::table('permit_declarations')->insert([
            'application_id' => $declaration['application_id'], 'declaration' => $json,
            'signature_png' => base64_encode($png), 'fingerprint' => hash('sha256', $json.hash('sha256', $png)),
            'signed_at' => now(),
        ]);
    }

    private function hasInk(string $png): bool
    {
        $image = @imagecreatefromstring($png);
        if (! $image) {
            return false;
        }
        $ink = 0;
        for ($y = 0; $y < imagesy($image); $y++) {
            for ($x = 0; $x < imagesx($image); $x++) {
                $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                if ($color['alpha'] < 64 && min($color['red'], $color['green'], $color['blue']) < 180 && ++$ink >= 20) {
                    return true;
                }
            }
        }

        return false;
    }
}
