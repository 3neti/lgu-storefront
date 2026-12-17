# Instant permit checkout pilot

## Configure one classification

Deploy the checkout code to staging with a separate database, staging application URL, and test-only payment credentials and receipt numbers. Use an authorized test classification and confirm the charge, signatory, validity period, receipt format, numbering, and permission to issue automatically with the municipality before a live pilot.

Apply the migrations with `php artisan migrate --no-interaction`. Publish the definition as an active administrator using that environment's administrator ID:

```sh
php artisan permits:publish-staff-workflow example-municipality 10 \
  --file=app/Domain/BusinessPermits/Definitions/instant-permit.v1.yaml
```

Use the returned definition ID and the exact active storefront SKU in the `instant` map in [config/permit-workflow.php](config/permit-workflow.php). Leave other SKUs out of that map. The sample IDs, SKU, fee, and authority below are placeholders for staging.

```php
'instant' => [
    'MAYOR-REPLACE-ME' => [
        'definition_id' => 42,
        'amount' => '12.34',
        'authority' => 'TEST ONLY – staging authorization reference',
        'municipality' => 'Example Municipality',
        'signatory_name' => 'Test Signatory',
        'signatory_title' => 'Municipal Mayor',
        'heading' => 'TEST Business Permit',
        'statement' => 'Issued for staging acceptance only.',
        'receipt_heading' => 'TEST Official Receipt',
        'pool' => 'staging-pilot',
        'permit_prefix' => 'TEST-PILOT',
        'valid_days' => 30,
        'preparer' => 11,
        'verifier' => 12,
        'approver' => 13,
    ],
],
```

Set `amount` to the approved PHP fee as a decimal string with two places. Checkout uses this amount and snapshots the policy on submission. Align the displayed catalogue fee with the approved checkout fee. Use three distinct active administrator IDs authorized for the automation roles. The issued permit number is the configured prefix followed by the application ID. Increment the YAML version to publish a replacement definition, and update the SKU mapping for future submissions.

## Receipt stock and automatic reconciliation

Load the authorized numbers for the configured pool. For a simulated test use clearly marked numbers:

```sh
php artisan permits:add-receipt-stock staging-pilot TEST-PILOT-0001 TEST-PILOT-0002
php artisan config:cache
php artisan schedule:list
```

Preserve leading zeros and the approved receipt series. The system allocates a number to a confirmed collection inside the fulfillment transaction. Stock exhaustion after payment leaves the transaction pending fulfillment. Replenish the same authorized pool to let the scheduled command retry. Do not ask a paid applicant to pay again.

Use the staging x-change connection for a provider-backed acceptance run. Configure `XCHANGE_QR_ENABLED`, `XCHANGE_QR_BASE_URL`, `XCHANGE_QR_CLIENT_ID`, `XCHANGE_QR_CLIENT_SECRET`, and `XCHANGE_QR_SETTLEMENT_RAIL` through deployment secrets. The disposable browser harness uses a simulated provider. It does not exercise staging provider credentials.

Run Laravel's scheduler once per minute through the staging hosting service or cron, for example:

```cron
* * * * * cd /var/www/lgu && /usr/bin/php artisan schedule:run
```

Use the staging application's actual path, PHP binary, and service account. Confirm that `schedule:list` shows `permits:reconcile-instant` every minute. To trigger the same job manually on an isolated staging database, run `php artisan permits:reconcile-instant --no-interaction`. Review job output and the affected checkout's `exception` field if a confirmed payment does not fulfill. Remove the SKU from the instant map and refresh cached configuration to stop new instant submissions. Handle submitted cases through their pinned policy.

## Staging acceptance

1. Sign in as a test applicant, select the eligible SKU, and submit a single permit application. Verify the configured fixed amount on the payment page.
2. Generate QR Ph using the staging test integration. Confirm there are no downloads before payment confirmation. Complete the test payment and let the scheduled command reconcile it.
3. Download the permit and receipt. Verify their test markings, amount, stock number, permit details, and ownership. Refresh several times and confirm the files and allocation remain unchanged.
4. Using a separate test account, open both document URLs and verify they return 404. Confirm an unlisted SKU follows staff review.
5. Record the staging URL, SKU, workflow definition ID, test payment reference, receipt and permit numbers, and results. Keep credentials and applicant data out of the report.

For an isolated local rehearsal with a disposable database and simulated provider:

```sh
PERMIT_RECORDING_PROFILE=instant tests/e2e-pw/record-permit-scenario.sh
```

This checks the two PDFs, repeated refreshes, single fulfillment, and access from a second account. It runs the reconciliation command through a test-only endpoint and does not prove staging scheduler or provider connectivity.

### ₱5.00 development rehearsal

From a local checkout with the current migrations, the permit catalog, and Playwright with Chromium installed, run:

```sh
PERMIT_RECORDING_PROFILE=development tests/e2e-pw/record-permit-scenario.sh
```

The command creates a fresh database and seeds the one-SKU Micro industry rule. The browser creates, reviews, and publishes a new self-service YAML version in Bagisto Admin, then activates the pilot using that exact version. It verifies the workflow’s definition ID and YAML hash, the ₱5.00 reconciliation, both PDFs, retry safety, and cross-account access denial. The fixture uses the municipal system actor and test receipt `TEST-001`. The server and disposable database are removed on exit. The local storefront's publication and activation records are unchanged.

Set `PERMIT_RECORDING_DIR` to an output directory to keep the applicant video, the reviewed YAML and screenshot, and both test PDFs. Set `PERMIT_PLAYWRIGHT_MODULE` to the installed Playwright module path if Node cannot resolve it from this checkout.

### ₱5.00 office-coordination rehearsal

```sh
PERMIT_RECORDING_PROFILE=commissioned tests/e2e-pw/record-permit-scenario.sh
```

The browser publishes an office-coordination YAML version, then previews and publishes both fee revisions through the Admin fee rules editor. It verifies that existing applications stay pinned when a replacement revision is activated. It verifies that the altered-premises application stays pinned to that exact definition and hash through Engineering review, payment, receipt, certification, and permit release. The revised assessment is ₱5.00, and QR Ph is simulated. Set `PERMIT_RECORDING_DIR` to retain the YAML review, published YAML, applicant walkthrough, and test PDFs.

### ₱5.00 standard staff-reviewed rehearsal

```sh
PERMIT_RECORDING_PROFILE=staff tests/e2e-pw/record-permit-scenario.sh
```

The browser publishes a staff-reviewed YAML version in Bagisto Admin, selects it in the staffing settings, and verifies its exact definition ID and YAML hash through permit release. Three separate accounts prepare, verify, and approve the ₱5.00 assessment. The test uses simulated QR Ph, a staff-recorded test receipt, and checks both PDF downloads, public verification, and denial from another account. The command saves applicant and staff recordings, the published YAML, the review screenshot, and the test PDFs in `PERMIT_RECORDING_DIR` or `/private/tmp/lgu-permit-recording`.

## Rehearse on the regular local storefront

With Herd serving `http://lgu.test`, apply the migrations and enable the local simulator. Set `PERMIT_LOCAL_SIMULATION_REVISION` to the published development revision and `PERMIT_LOCAL_SIMULATION_DEFINITION` to its matching self-service definition. The two-SKU setup uses revision 16 and self-service definition 50. For office and staff rehearsals, configure the three active development accounts `lgu-r16-preparer@example.test`, `lgu-r16-verifier@example.test`, and `lgu-r16-approver@example.test` with the corresponding assessment and Treasury or release permissions. Assign the test approver to Engineering for the office rehearsal.

```sh
node tests/e2e-pw/local-rehearsal.cjs all
# Or select self-service, office, or staff instead of all.
```

The command refuses to start while a pilot is active. It creates a separate test applicant per path, restricts temporary checkout activation to that applicant, and uses simulated QR Ph. The office path uses the Engineering correction to reach ₱5.00. The staff path keeps the pilot inactive and gives only its test applicant a temporary workflow selection. Test applications and completed documents remain in the local database for inspection. The command stops its own activation and removes the staff test scope on success, failure, or interruption. Both scopes also expire after ten minutes.

The output directory contains browser recordings, both downloaded PDFs per workflow, and the completed workflow references. Set `PERMIT_RECORDING_DIR` to choose the parent directory and `PERMIT_PLAYWRIGHT_MODULE` if Node needs the path to an installed Playwright module.

## Development acceptance

Project maintainers can approve any classification for development exercises and act in the Treasury and permitting roles using test accounts. Use simulated QR Ph and test receipt and permit numbers. These decisions apply to the development environment. Each licensing LGU supplies its own commissioning approvals for live use.

The pricing suite checks the 58-row development fee mapping and the paired Fresh Fish Retailer and Egg Dealer scenarios. It verifies the mapped amounts and confirms that unresolved determinations withhold the total. The browser rehearsal uses representative classifications to exercise self-service, office coordination, and staff review with a ₱5.00 simulated checkout and both PDF downloads. See the [rehearsal commands](README.md#browser-rehearsals).

## Go-live checklist for the first SKU

Record the approvals and the supervised transaction results in the [Treasury and permitting office sign-off packet](INSTANT-CHECKOUT-PILOT-SIGN-OFF.md).

Complete and record both office sign-offs before the supervised live transaction. Keep the target deployment restricted to authorized testers until the transaction passes and both offices accept the results. The local ₱1 acceptance run provides evidence of the checkout behavior. Use the municipality's approved fee for the supervised live transaction on the target deployment.

### Treasury sign-off

- [ ] Approve the exact SKU, the fixed PHP amount displayed and charged, and the fee authority reference. Confirm the amount covers every charge required for this automatic path.
- [ ] Approve the live QR Ph payee, receiving account, settlement arrangements, and any provider fees. Identify the report Treasury will use to match provider confirmation to actual settlement.
- [ ] Approve the downloadable PDF as the official receipt for this path and approve its layout, required fields, receipt series, and initial stock. Confirm the numbers are reserved for this checkout and will not be manually assigned elsewhere. If the municipality requires staff to complete a printed receipt, hold automatic receipt delivery.
- [ ] Name the owner for reconciliation, receipt stock monitoring, and paid exceptions. Record the Treasury approver, date, and approval reference.

### Permitting office sign-off

- [ ] Approve the exact SKU and qualifying applications. Route cases with outstanding inspections, clearances, variable fees, or other requirements to staff review.
- [ ] Approve automatic issuance, the signatory and signing method, the permit PDF, the numbering rule, and the issuance and validity rules. Record the applicable municipal authority.
- [ ] Verify which staff accounts the published workflow uses for preparation, verification, and approval. Record the permitting approver, date, and approval reference.

### Supervised live transaction

1. Apply the migrations on the target deployment, publish and pin the approved workflow, and map only the approved SKU. Load the authorized receipt stock. Verify that the scheduler is running every minute, the deployment uses its public HTTPS URL, and access remains restricted to authorized testers.
2. Have a designated applicant submit one eligible application. Confirm the displayed fee and QR Ph payee before paying once. Record the application and payment references. Before provider confirmation, verify that neither PDF is available.
3. Leave the payment status button alone. Observe the scheduled reconciliation confirm the exact amount and complete fulfillment. Verify one payment, one Treasury collection, one receipt number allocation, and one issued and released permit. Refresh the checkout and verify it creates no duplicate records.
4. Download both PDFs from the applicant's account. Treasury checks the receipt number against the approved stock and matches the amount and payment reference to the actual settlement report. The permitting office checks the permit number, signatory, and validity dates, then scans the public verification QR. From a separate signed-in account, confirm both document download URLs return HTTP 404.
5. Log the target URL, SKU, fee, published workflow version, application and payment references, reconciliation time, settlement reference, receipt number, permit number, and both offices' acceptance. Keep credentials and applicant data out of the report. If settlement is pending or any check fails, keep public activation on hold. Assign the exception to the named owner and recover the existing transaction without asking the applicant to pay again.

### Activate a commissioned rule revision

In Bagisto Admin, open **Permit Workflow → Pilot activation**. Select the published rule revision and the municipality's published office workflow if the revision requires Engineering. **Check pilot readiness** lists the included classifications and any blockers. Once the supervised transaction and scheduler checks are complete and both offices have signed off, enter the sign-off reference and choose **Activate pilot**.

A new activation applies to new submissions on this storefront. Existing applications keep their rule revision and checkout policy. For an emergency pause of new instant submissions, remove the affected SKU from the deployment's instant map and refresh cached configuration. To change approved fees or authority, keep public access restricted while updating the deployed instant policy and activating the replacement revision.

### Public activation

- [ ] Treasury and the permitting office accept the supervised transaction results, including actual settlement and both final PDFs.
- [ ] Confirm that only the approved SKU uses instant checkout and that an unlisted SKU follows staff review. Record the activation owner and time.
- [ ] Verify the pause procedure. Remove the SKU from the instant map and refresh cached configuration to stop new instant submissions while preserving existing checkouts and their pinned policies for reconciliation and fulfillment.

## Local staging rehearsal on December 13, 2026

Chromium passed on the isolated listener at `http://lgu.test:8765` with only
`MAYOR-MANUFACTURER-1` enabled at a synthetic PHP 12.34 fee. The reconciliation command
processed the simulated payment, allocated one receipt number, and issued one
permit. Both PDFs downloaded and retained identical contents over three refreshes.
A second authenticated account received HTTP 404 for both document URLs.

The disposable environment uses the same hostname as the Herd site on a separate
port. Live provider connectivity and the staging scheduler daemon require their
own acceptance run.

## Real ₱1 QR Ph acceptance on December 13, 2026

The team tested `MAYOR-MANUFACTURER-1` at ₱1.00 on the regular local Herd site
(`http://lgu.test`). The applicant created payment request 296 and paid the
real QR Ph code once. The running Laravel scheduler called
`permits:reconcile-instant`, confirmed the full 100 centavos through x-change,
and completed fulfillment without a manual status check.

The signed-in test applicant downloaded permit `TEST-HERD-461` and official
receipt `TEST-HERD-EB8669CCEA` as PDFs. Both files stayed byte-identical across
three refreshes. A second signed-in customer received HTTP 404 for each
download URL.

The team stopped the temporary scheduler and restored the local configuration
after the test. The payment and test documents remain recorded in the local
database. This run verified the real provider and automatic reconciliation
on Herd. A municipal deployment still needs its own scheduler and authorized
configuration.
