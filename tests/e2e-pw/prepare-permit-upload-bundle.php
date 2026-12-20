<?php

use Symfony\Component\Yaml\Yaml;

$root = dirname(__DIR__, 2);
$fixture = $root.'/tests/Fixtures/blank-store-commissioning';
require $root.'/vendor/autoload.php';

$script = getenv('PERMIT_COMPANION_SCRIPT') ?: 'companion.yaml';
if (! preg_match('/\A[a-z][a-z0-9.-]*\.yaml\z/D', $script)) {
    throw new InvalidArgumentException('Select a walkthrough YAML fixture.');
}
$source = getenv('PERMIT_COMPANION_SCRIPT_FILE') ?: $fixture.'/'.$script;
$manifest = Yaml::parseFile($source)['inputs'];
$files = [
    '01-catalogue.csv' => 'catalogue',
    '02-classifications.xlsx' => 'classifications',
    '03-offices-and-roles.yaml' => 'officeAndRoleTemplates',
    '04-questions.xlsx' => 'questions',
    '05-fixed-fee-rules.yaml' => 'feeRules',
    '06-staff-workflow.yaml' => 'workflow',
    '07-ipil-reference-artwork.pdf' => 'permitArtwork',
    '08-sample-business-registration.pdf' => 'registrationDocument',
    '09-sample-proof-of-premises.pdf' => 'premisesDocument',
    '10-sample-signature.png' => 'sampleSignature',
];
$output = $argv[1] ?? '';
if ($output === '' || file_exists($output) || is_link($output)) {
    fwrite(STDERR, "Supply a new path for the upload ZIP.\n");
    exit(1);
}
$zip = new ZipArchive;
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Could not create the upload ZIP.');
}
foreach ($files as $name => $input) {
    if (! $zip->addFile($root.'/'.$manifest[$input], $name)) {
        throw new RuntimeException('Missing fixture '.$input);
    }
}
$zip->addFile($fixture.'/walkthrough.yaml', 'walkthrough.yaml');
$zip->addFile($source, 'companion.yaml');
$zip->addFromString('README.txt', <<<'GUIDE'
New Business Permit walkthrough · local rehearsal only

1. From Guided Commissioning, import 01-catalogue.csv in Bagisto as Products.
2. Preview and apply 02-classifications.xlsx under Lines of Business.
3. Import starter offices and roles with municipality key browser-test.
   The starter importer loads the same records shown in 03-offices-and-roles.yaml.
   The launcher provides three synthetic staff accounts.
4. Import, publish, and select 04-questions.xlsx.
5. Save 05-fixed-fee-rules.yaml for preview using browser-test, review, publish,
   and select it. The Micro Industry charge is PHP 300.00.
6. Create a workflow draft from 06-staff-workflow.yaml and publish it for
   browser-test. Select it in Multiple officers mode and review and publish
   the staffing settings.
7. Under Permit templates, review the Ipil reference design and built-in sample
   signature. Save its layout as a draft, open the specimen, then publish and
   select it. 07-ipil-reference-artwork.pdf is the source artwork.
8. Open the storefront, attach PDFs 08 and 09, and submit a signed Micro Industry application. Use the
   staff queues to review, prepare, verify, and approve the assessment.
9. Prepare payment, then sign in as the applicant and simulate QR Ph. Treasury
   records collection and a synthetic receipt. Authorize, issue and release
   the permit. Download both PDFs and check public permit verification.

companion.yaml lists the guided steps and walkthrough.yaml controls the shortcuts.
This ZIP has no passwords.
GUIDE);
if (! $zip->close()) {
    throw new RuntimeException('Could not finish the upload ZIP.');
}
