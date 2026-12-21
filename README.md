# Municipal Services

An application for browsing municipal services and processing business permit applications, from the initial application through payment, issuance, and public verification.

The current catalogue focuses on Mayor’s Permit fees organized by business classification. The included fee schedules and reference documents are development inputs; each municipality must review and configure its own fees, legal references, and procedures before use.

For local Composer bootstrap and per-LGU setup, see [Getting Started](GETTING-STARTED.md) and the [deployment implementation plan](DEPLOYMENT-PLAN.md).

See the [documentation home](docs/index.md) for operator guides and instructions for building the MkDocs site.

## Why we chose Bagisto

Bagisto provides a catalogue, customer accounts, staff permissions, an Admin panel, and native orders and invoices. Applicants get a familiar storefront for municipal services. The project can build on those commerce features and focus on the work specific to LGUs.

The municipal assessment owns the amount due. Its approved charges become the Bagisto order lines, and the invoice records the same amount after confirmed payment. A later catalogue price change leaves approved checkout amounts intact.

LGU Storefront adds signed permit intake and fee rules, versioned YAML workflows informed by Stash, QR Ph and settlement confirmation through x-change, Treasury reconciliation and receipt groups, and permit PDF mail merge informed by the EMS template workflow. Guided Commissioning lets each LGU select its own settings. See the [architecture guide](ARCHITECTURE.md) for how those components work together.

## Install a tagged release

From the parent directory where you want the new instance, run:

```bash
composer create-project --no-interaction --prefer-dist \
  --repository='{"type":"vcs","url":"https://github.com/3neti/lgu-storefront.git"}' \
  3neti/lgu-storefront acme 0.1.0
cd acme
npm ci
npm run build:workflow-editor
```

Continue with the manifest and database configuration in [Getting Started](GETTING-STARTED.md), then run `composer lgu:bootstrap`. Each LGU needs its own database and commissioning inputs.

## Business permit workflows

Applicants select a business classification, sign in, and submit business details. The application page shows the next required step and makes the approved assessment, receipt, and released permit available as the workflow progresses.

| Workflow | How it runs |
|---|---|
| Self-service | An authorized fixed-fee classification uses the municipal system actor for assessment and approval. Confirmed QR Ph payment triggers receipt allocation and permit fulfillment. |
| Office coordination | A published rule can route altered premises to Engineering before assessment. Engineering may correct the charge classification while preserving the applicant’s declaration. Treasury can record the receipt before post-payment certification and permit release. |
| Standard staff review | Staff review the application. Three separate accounts prepare, verify, and approve the assessment. Treasury records collection and receipt, then authorized staff issue and release the permit. |

The QR code on the released permit opens public verification. The payment QR Ph code appears on the approved assessment’s payment page. Treasury controls receipt numbering through manually recorded numbers or preassigned stock for authorized self-service.

The next citizen journey is tracked in the [implementation compass](CITIZEN-PERMIT-JOURNEY-COMPASS.md) and [delivery plan](CITIZEN-PERMIT-JOURNEY-PLAN.md).

## Commissioning in Admin

Open **Permit Workflow** in Admin to import starter offices and role templates, assign staff, and create, review, and publish versioned YAML workflows. The **Fee rules editor** previews fixed fees, no-charge outcomes, and the Engineering site-visit exception for up to two pilot classifications in one commissioning category.

Publishing makes a version available for selection. **Check pilot readiness** checks the selected rule revision, workflows, payment setup, staffing, and receipt stock. Activation applies to new submissions. Existing applications retain their pinned revisions. Admin can deactivate new pilot submissions while retaining the recorded activation and applications.

See the [pilot runbook](INSTANT-CHECKOUT-PILOT.md) and [municipal sign-off packet](INSTANT-CHECKOUT-PILOT-SIGN-OFF.md) for setup and rollout.

## Local development

The project uses PHP 8.4, Composer, MySQL, and Node.js. For this development installation, Laravel Herd serves the storefront at [lgu.test](http://lgu.test) and the staff administration area at [lgu.test/admin](http://lgu.test/admin).

Local configuration is stored in `.env`. On a fresh checkout, copy `.env.example` to `.env`, configure the application URL and a dedicated MySQL database, and install the project dependencies. Keep credentials and application keys out of version control. The database also needs the application’s migrations and required initial data before the storefront and workflow can be used.

The application URL is used in public verification links. Configure a URL that the intended audience can reach before issuing permits; a local `.test` address is only suitable for local development.

QR Ph integration is disabled by default in `.env.example`. The `XCHANGE_QR_*` settings configure the payment provider when enabled. Use the appropriate provider environment and account for the intended use, and never commit its credentials.

## Catalogue and reference materials

- [Mayor’s Permit fee workbook](resources/catalog/mayor-permit-fees.xlsx)
- [Reusable service catalogue template](resources/catalog/service-catalogue-template.xlsx)
- [Service catalogue example](resources/catalog/service-catalogue-example.xlsx)
- [Fresh Fish Retailer and Egg Dealer question-import example](resources/catalog/permit-question-catalogue-example.xlsx)
- [Mayor’s Permit fee reference](resources/reference/assessment/Mayor%20Permit%20Fee.pdf)
- [Business tax computation sample](resources/reference/assessment/Computation%20for%20Business%20Tax%20Sample.pdf)
- [Reference documents](resources/reference/)

The workbooks are starting points for preparing a municipality’s catalogue. Confirm the applicable classifications, charges, and source documents before using them for actual assessments.

## Running the lifecycle scenario

With the local application and database configured, run:

```sh
php artisan permits:scenario --no-interaction
```

This exercises the permit lifecycle with synthetic data and simulated payment, then rolls back its database changes. It does not make a real payment.

## Workflow YAML editor

Build the Bagisto Admin editor with `npm install` followed by `npm run build:workflow-editor`. The workflow screen loads these assets when available and provides the plain YAML field as a fallback. Both editors use the same server-side preview and save validation.

## Commission measured fees

In **Permit Workflow**, publish and select the application questions first. A per-employee charge requires a shared integer `employee_count` question. An area charge requires a shared decimal `floor_area_m2` question in m², with a positive minimum and two decimal places. Both must be marked required where their rules apply.

In **Fee rules editor**, import the LGU’s fee YAML, review the draft, then publish and select the revision for new staff-reviewed applications. The review shows the selected question revision and sample calculations. It checks floor-area coverage against the allowed answers and checks the virtual Bagisto charge products. Signed answers, the applicable rules, and the calculated lines are frozen at submission and carried into the independently approved assessment.

For a paired development application, use the [Fresh Fish Retailer and Egg Dealer questions](tests/Fixtures/lob-measured-questions.xlsx) and [fee rules](tests/Fixtures/lob-measured-fees.yaml). Register both classifications and create the four virtual charge products named in the YAML before importing. The example applies two activity charges and asks for employee count and floor area once. It charges the shared occupation and premises components once each.

Run both cases in Chromium with the [measured-fee rehearsal profile](tests/Fixtures/blank-store-commissioning/measured-fees/manifest.json):

```sh
PERMIT_RECORDING_PROFILE=measured-fees tests/e2e-pw/record-permit-scenario.sh
PERMIT_RECORDING_PROFILE=measured-fees PERMIT_MEASURED_FEE_LGU=riverglen tests/e2e-pw/record-permit-scenario.sh
```

Each profile commissions the same development SKU through Admin in a disposable store. The [Ipil schedule](tests/Fixtures/measured-permit-fees.yaml) totals ₱5.00 and ₱6.00 at 100.00 m² and 100.01 m² with two employees. The [Riverglen schedule](tests/Fixtures/riverglen-measured-permit-fees.yaml) totals ₱5.50 and ₱7.50 for those same signed inputs. The profile verifies simulated QR Ph, the Bagisto order and the paid invoice. Screenshots, recordings and JSON evidence stay in the local recording directory. The live pilot stays inactive.

To run the [paired Fresh Fish Retailer and Egg Dealer rehearsal](tests/Fixtures/blank-store-commissioning/paired-measured-fees/manifest.json):

```sh
PERMIT_RECORDING_PROFILE=paired-measured-fees tests/e2e-pw/record-permit-scenario.sh
```

Each application signs one employee count of two and one shared floor area. The run checks two activity charges, one shared occupation fee and one shared premises fee. The assessment, simulated QR Ph payment and paid Bagisto invoice must agree at ₱7.50 for 100.00 m² and ₱8.50 for 100.01 m². The captures stay local and the live pilot stays inactive.

## Building Permit development slice

In **Permit Workflow → Commissioning guide → Building Permit commissioning**, select the published standard office workflow, assign an eligible Engineering officer, and enter the fixed fee in centavos. Create a virtual Bagisto product with SKU `SERVICE-BUILDING-PERMIT` for the invoice. Commissioning checks the workflow, product, and three independent assessment actors before publishing. The service then appears on the storefront and in **My applications**.

The applicant submits project details, a site-plan PDF and a proof-of-authority PDF. The submitted documents and fee revision are pinned. Engineering reviews the documents before assessment and certifies after Treasury records the receipt. Staff then authorize and release a development Building Permit PDF. Use the development QR simulator on `lgu.test`; this service requires simulated payment.

Run the rollback-only lifecycle in a blank-catalogue disposable store:

```sh
PERMIT_RECORDING_PROFILE=building-permit tests/e2e-pw/record-permit-scenario.sh
```

The scenario checks a missing document, a changed fee revision, rejected wrong-office work, assessment readiness, the ₱300.30 simulated payment and Bagisto invoice, official receipt, certification, release, and public verification. The live pilot stays inactive.

For the same flow through real Admin and applicant screens in Chromium, run:

```sh
PERMIT_RECORDING_PROFILE=building-browser tests/e2e-pw/record-permit-scenario.sh
```

The browser profile publishes the Building Permit configuration, tests required PDF uploads and authorized Engineering access, and rejects early assessment and payment actions. It publishes a replacement fee before review, then checks the pinned ₱300.30 payment against the paid Bagisto invoice. It downloads both PDFs, verifies the public QR from the issued permit, and checks another applicant cannot download either document. It keeps screenshots, PDFs, and the result in the local recording directory.

Guided Commissioning lets an operator set the Building Permit fee, required PDFs, and published permit template. New submissions retain those choices on their published revision. Earlier applications keep the checklist and template they were submitted under.

```sh
PERMIT_RECORDING_PROFILE=riverglen-building tests/e2e-pw/record-permit-scenario.sh
```

In the disposable Riverglen Chromium store, one operator saves the artwork as a draft. A second operator finds the disabled draft in Guided Commissioning, reviews and publishes the template, then selects it for the first configuration. The runner verifies both operators in the database audit. It requires a site plan and construction scope, submits at ₱425.00, then publishes ₱575.00 with the default checklist and layout. The first application retains its fee, documents, and Riverglen template through simulated QR Ph, invoicing, Treasury receipting, permit release, and public verification. A second submission uses the replacement revision.

During Building Permit Engineering review, choose **Request document replacement**, select the PDF, and enter a reason. The applicant uploads the replacement from the application page. The task returns to the Engineering inbox, with links to the original and each replacement. Assessment stays blocked until Engineering records its outcome. The replacement leaves the submitted fee revision in place, and the approved assessment records the reviewed document hashes.

```sh
PERMIT_RECORDING_PROFILE=building-corrections tests/e2e-pw/record-permit-scenario.sh
```

The Chromium correction profile replaces the site plan and compares both downloads with their original bytes. It tests applicant ownership, the Engineering and approval gates, the pinned ₱300.30 simulated checkout and Bagisto invoice, and the receipt and released permit PDFs.

After approval and before QR Ph issuance, the assigned Building Permit Engineering officer can use **Return approved Building Permit for document correction** on the office coordination page. This supersedes the approval and cancels any unused Bagisto checkout. The applicant uploads the replacement, Engineering records its re-review, and staff prepare, verify, and approve a new assessment under the original fee revision. If QR Ph has already been issued, Treasury must reconcile it before Engineering can return the application. Only a provider-confirmed final-unpaid outcome permits a replacement checkout. Pending payments stay on hold, and confirmed payments proceed through Treasury collection and receipt.

```sh
PERMIT_RECORDING_PROFILE=building-approved-corrections tests/e2e-pw/record-permit-scenario.sh
```

The Chromium profile verifies HTTP 410 on the old checkout, a canceled order with zero invoices, a matching paid replacement invoice for ₱300.30, and the final PDFs.

To rehearse issued Building Permit QR Ph reconciliation, run:

```sh
PERMIT_RECORDING_PROFILE=building-issued-qr tests/e2e-pw/record-permit-scenario.sh
```

The runner uses separate disposable stores for confirmed, final-unpaid, and pending outcomes. It retries each Treasury check, keeps the original payment and invoice for confirmed cases, and preserves the hold for pending cases. For final unpaid, it verifies Engineering re-review, the canceled original checkout, and a single paid replacement invoice for the pinned ₱300.30 fee.

After recording the original official receipt and before authorization, Treasury can open a development Building Permit correction with a corrected total, authority reference, and reason. An increase needs the exact supplemental simulated payment and a separately numbered official receipt. A decrease needs a recorded simulated credit or refund for the exact overpayment. The original assessment, Bagisto invoice, and receipt remain intact. The released permit shows the correction reference and reconciled total.

```sh
PERMIT_RECORDING_PROFILE=building-treasury tests/e2e-pw/record-permit-scenario.sh
```

The three Chromium cases use disposable stores to exercise a ₱50.00 increase, a ₱50.00 credit, and a ₱50.00 refund. They verify wrong-amount rejection, release holds, safe retries, and public QR verification. The pilot stays inactive.

## Excavation Permit commissioning

Use the Excavation Permit section in Guided Commissioning to select its Engineering workflow, required PDFs, fixed development fee, and published permit template. The service uses a separate virtual SKU, `SERVICE-EXCAVATION-PERMIT`. Its selection is independent of Building Permit.

```sh
PERMIT_RECORDING_PROFILE=excavation-permit tests/e2e-pw/record-permit-scenario.sh
```

The clean-store Chromium rehearsal commissions Riverglen’s excavation and restoration plans, ₱650.00 fee, and excavation artwork. It verifies Engineering and assessment gates, simulated QR Ph, the matching Bagisto invoice, Treasury receipt, and the released permit’s public QR. One operator leaves the Excavation Permit template as a draft. A second operator resolves the blocker in Guided Commissioning, reviews and publishes the template, and publishes the first fee revision. The runner checks both operators in the database audit. It verifies that the existing Building Permit keeps its ₱425.00 pin and the first Excavation Permit keeps its ₱650.00 pin through release. A second Excavation application uses the newly selected ₱725.00 revision.

Before assessment, Engineering can return a required Excavation Permit PDF from the office task. The applicant replaces it from My Applications. The task retains the original and replacement, records the reviewer and review reference, and blocks assessment until Engineering accepts the documents.

```sh
PERMIT_RECORDING_PROFILE=excavation-corrections tests/e2e-pw/record-permit-scenario.sh
```

The Chromium profile returns the site restoration plan, compares both PDF versions, and verifies that payment is unavailable during the return, replacement review, and assessment approval. The original ₱650.00 revision remains pinned through release even after a replacement fee is published.

After approval and before QR Ph issuance, Engineering can return an Excavation Permit document. The return supersedes the approval and cancels the prepared Bagisto checkout. Once the applicant uploads the replacement, Engineering re-reviews it and staff prepare, verify, and approve a new assessment under the original fee revision.

```sh
PERMIT_RECORDING_PROFILE=excavation-approved-corrections tests/e2e-pw/record-permit-scenario.sh
```

This Chromium profile replaces the restoration plan after approval, verifies the old checkout returns HTTP 410, and checks that the canceled order has zero invoices. The replacement assessment and single paid invoice each remain ₱650.00. The profile also rejects a return attempt after QR Ph is issued and before Treasury reconciliation.

If QR Ph was already issued, Engineering opens the original request in Permit Treasury. A confirmed payment keeps the existing checkout and invoice and proceeds to collection and receipt. An exact provider result showing the request is finally closed unpaid allows Engineering to return the documents. A pending or ambiguous result holds the original checkout and keeps the correction blocked.

```sh
PERMIT_RECORDING_PROFILE=excavation-issued-qr tests/e2e-pw/record-permit-scenario.sh
```

The Chromium runner uses a separate disposable store for each simulated outcome. It retries Treasury reconciliation and verifies that only final unpaid permits a replacement checkout, with the original ₱650.00 revision preserved.

After recording the official receipt and before authorization, Treasury can record a corrected Excavation Permit total with an authority reference and reason. An increase needs the exact supplemental simulated QR Ph payment and its own receipt number. A decrease needs a recorded simulated credit or refund for the exact overpayment. The original assessment, invoice, and receipt are preserved. The released permit carries the correction reference and reconciled total.

```sh
PERMIT_RECORDING_PROFILE=excavation-treasury tests/e2e-pw/record-permit-scenario.sh
```

The three Chromium cases start from ₱650.00. They verify the ₱50.00 supplemental payment or overpayment decision, wrong-amount release holds, duplicate-free retries, and the released permit’s public verification QR.

## Demolition Permit and shared service commissioning

Engineering permits share the same Guided Commissioning form. Each registered service has an independent storefront label and availability, a published office workflow, a fixed fee revision, a required PDF checklist, and a permit template. Changing storefront visibility preserves applications already underway. Existing Building and Excavation selections are read from their original settings until they are published through the shared form.

```sh
PERMIT_RECORDING_GUARDED_WORKFLOW=1 PERMIT_RECORDING_PROFILE=demolition-permit tests/e2e-pw/record-permit-scenario.sh
```

The Demolition Chromium rehearsal checks the demolition and debris management plans, the custom storefront label and visibility, the guarded office workflow, and the ₱850.00 checkout through release. It also verifies the existing ₱425.00 Building Permit and ₱650.00 Excavation Permit selections, pinned fee and template, and revision and application hashes.

Before assessment, Engineering can return the Demolition Permit’s debris management plan from the office task. The applicant replaces it in **My Applications**. The correction history retains both PDFs and the staff review reference, and the assessment records the reviewed document hashes under the original fee revision.

```sh
PERMIT_RECORDING_PROFILE=demolition-corrections tests/e2e-pw/record-permit-scenario.sh
```

This profile uses guarded office workflow v2. Chromium verifies that an unassigned officer cannot return the document, assessment waits for Engineering review, and QR Ph remains unavailable until approval. Publishing a ₱925.00 replacement revision leaves the original ₱850.00 assessment and checkout pinned.

After assessment approval and before QR Ph issuance, Engineering can return the Demolition Permit’s debris management plan through the same guarded correction workflow. The return preserves the superseded assessment and cancels its unpaid checkout. The replacement plan must pass Engineering re-review and a new assessment approval under the original fee revision.

```sh
PERMIT_RECORDING_PROFILE=demolition-approved-corrections tests/e2e-pw/record-permit-scenario.sh
```

The profile checks that the original checkout returns HTTP 410 and its Bagisto order has zero invoices. It verifies that the replacement assessment and single paid invoice stay at ₱850.00 after a ₱925.00 revision is published.

To rehearse a correction after QR Ph issuance, run all three simulated provider outcomes in Chromium.

```sh
PERMIT_RECORDING_PROFILE=demolition-issued-qr tests/e2e-pw/record-permit-scenario.sh
```

Confirmation retains one ₱850.00 payment and invoice through release. A pending payment holds the correction. A final-unpaid result closes the original checkout and allows replacement checkout only after Engineering re-review and fresh approval under the pinned revision.

To rehearse Demolition Permit Treasury corrections after the ₱850.00 payment has been receipted, run the three simulated cases in Chromium.

```sh
PERMIT_RECORDING_PROFILE=demolition-treasury tests/e2e-pw/record-permit-scenario.sh
```

The increase requires a ₱50.00 supplemental QR Ph payment and receipt for a reconciled total of ₱900.00. The credit and refund each reconcile to ₱800.00. The rehearsal checks that wrong amounts hold release, retries preserve the original invoice and receipt without duplicates, and the released permit shows the reconciliation with a working public QR.

### Four-service storefront rehearsal

```sh
PERMIT_RECORDING_PROFILE=demolition-permit PERMIT_RECORDING_FOUR_SERVICES=1 tests/e2e-pw/record-permit-scenario.sh
```

In a disposable store, the rehearsal imports New Business Permit classifications and questions, selects its fee revision, and checks the four commissioned services on the homepage and in My Applications. It hides and reprices Demolition, verifies that both pages remove its card, then restores the card and submits a new application at ₱925.00. Existing applications retain their original fee pins, including the ₱850.00 Demolition application through simulated checkout and release.

Add `PERMIT_RECORDING_FULFILL_ALL=1` to take all four original applications through release for the same applicant. The runner checks simulated payment, paid Bagisto invoices, receipts, permits, released status in My Applications, inbox notifications, and cross-account download denials. Captures and the fulfillment audit are written locally to the rehearsal output directory.

Add `PERMIT_RECORDING_RENEW_BUSINESS=1` alongside both options to renew the newly issued Business Permit in the same store. The signed renewal stays at ₱525.00 through simulated checkout and release after a replacement ₱575.00 schedule is published. The audit also checks the original permit reference, carried-forward business details, and the three project permit pins.

In **Bagisto Admin → Permit Treasury → Cross-service reconciliation**, operators can trace the current assessment, fee revision, QR Ph confirmation, matching Bagisto invoices, official receipts, and release for each submitted application. The shared-store renewal rehearsal checks the five released applications alongside an issued ₱925.00 Demolition QR Ph that remains unpaid.

Add `PERMIT_RECORDING_TREASURY_HANDOFF=1` to the shared-store renewal rehearsal to have a second operator resume that pending Demolition payment from the report. The run verifies provider confirmation, the receipt and release status changes, duplicate-free retries, and unchanged reconciliation rows for the five earlier releases.

In **Permit Treasury → Treasury exceptions**, operators can recheck a payment using fresh provider evidence, recover a Bagisto invoice after exact confirmation, and complete missing official receipt groups. Add `PERMIT_RECORDING_TREASURY_EXCEPTIONS=1` to the handoff rehearsal to simulate all three holds. The rehearsal uses a one-centavo Demolition shortfall, an invoice write failure, and a renewal with general and processing receipts.

Add `PERMIT_RECORDING_TREASURY_ROLES=1` to the exception rehearsal to run the ₱925.00 Demolition handoff with custom Bagisto roles based on the commissioning templates. The runner checks separate Engineering, assessment, Treasury, and release actors, plus server-side denials for out-of-role requests.

Add `PERMIT_RECORDING_COMMISSION_ROLES=1` alongside the preceding options to preview and import the starter roles in Admin, configure the assessment permissions through Bagisto, and assign all six roles and Engineering membership before the handoff.

### Guarded office workflow

In **Workflow definitions**, load **Office coordination · corrections and holds** to preview the version 2 YAML. The flowchart shows the evidence required for each guarded transition. Document returns, replacement uploads, and payment holds can record an outcome while keeping the application at its current stage. A safely superseded approval returns to Engineering. Treasury corrections hold release until receipting or an exact Treasury decision reconciles the correction.

Version 1 remains available for existing pins. To run a Building or Excavation Chromium profile against the guarded version, set `PERMIT_RECORDING_GUARDED_WORKFLOW=1`. The runner checks the live and published flowcharts and exports the pinned definition hash and guarded task evidence.

## Renewal calculator

The renewal calculator uses the adopted gross receipts for one activity and returns an itemized tax and fee estimate in centavos. The [Fresh Fish Retailer fixture](tests/Fixtures/renewal-fresh-fish.yaml) reproduces historical assessment CAL-2026-001 at ₱14,535.00, including ₱10,710.00 in business tax and ₱3,825.00 in other fees. The [Egg Dealer fixture](tests/Fixtures/renewal-egg-dealer.yaml) preserves the 23 fixed amounts and the final base-plus-rate formula from the legacy catalogue.

For these development schedules, band bounds are inclusive, and each next band begins one centavo above the preceding maximum. The Egg Dealer schedule retains the source minimum of ₱1.00 and reports smaller bases as uncovered. The calculator uses exact rational arithmetic and rounds the completed tax line once, to the nearest centavo with halves rounded up. These boundary and rounding choices are explicit in the development fixtures. The calculator has no checkout or pilot activation entry point.

### Development renewal intake

In a development database with migrations applied, run `php artisan permits:publish-development-renewal <staff-workflow-id> <admin-id>` with a published staff workflow and an active admin. Set `PERMIT_DEVELOPMENT_RENEWAL_REVISION_ID` to the returned revision ID in the local environment.

In **My applications**, open a released Fresh Fish Retailer or Egg Dealer permit and choose **Renew this permit**. The renewal opens a separate draft with the issued business details and activities. Enter the receipts year and declared gross receipts, save, then review and sign. The signed declaration and selected schedule are pinned at submission. Staff review, prepare, verify, and approve the itemized assessment. The applicant can then see the approved amount in the renewal application.

The development calculation uses declared gross receipts as the assessment basis and supports a single configured activity or the published Fresh Fish Retailer and Egg Dealer pairing. Live renewal checkout is outside this slice. A local simulation can use `PERMIT_LOCAL_SIMULATION_RENEWAL_ASSESSMENT` to select one approved development Fresh Fish Retailer or Egg Dealer assessment on `lgu.test`. It uses the mapped virtual `DEV-RENEWAL-*` products and the local QR Ph simulator while the live pilot is inactive. This setup does not activate the pilot.

Run the Fresh Fish Retailer renewal rehearsal with Chromium:

```sh
PERMIT_RECORDING_PROFILE=fresh-fish-renewal tests/e2e-pw/record-permit-scenario.sh
```

The profile starts with a released permit in a disposable MySQL database. Chromium checks the carried-forward business details and activity, signs the renewal for ₱1,300,000.00 in gross receipts, and uses three staff accounts to approve the seven-line ₱14,535.00 assessment. The applicant pays with simulated QR Ph, and the rehearsal verifies each approved line on the native Bagisto order and paid invoice. Treasury records a test receipt, then staff authorize, issue, and release the renewed permit. The applicant downloads both PDFs. The runner uses Poppler (`pdftotext` and `pdftoppm`) and ZBar (`zbarimg`) to check the prior permit number, receipt reference, and validity dates and to open the QR verification page without signing in. The live pilot stays inactive. Screenshots, PDFs, and the result stay in `PERMIT_RECORDING_DIR` or a new temporary folder.

Run both Egg Dealer checkout cases in separate disposable stores:

```sh
PERMIT_RECORDING_PROFILE=egg-dealer-renewal tests/e2e-pw/record-permit-scenario.sh
```

| Signed gross receipts | Tax path | Assessment and payment |
| --- | --- | ---: |
| ₱2,000,000.00 | Last fixed band | ₱6,294.75 |
| ₱2,100,000.00 | ₱6,294.75 plus 0.28875% of the ₱100,000.00 excess | ₱6,583.50 |

The Egg Dealer specimen specifies business tax only. Each case checks the frozen band and tax, exact simulated payment, native Bagisto order and paid invoice, Treasury receipt, and public verification of the released permit. Captures go to the `band` and `formula` subfolders of the local output directory.

Run the paired renewal from a released permit listing both activities:

```sh
PERMIT_RECORDING_PROFILE=paired-renewal tests/e2e-pw/record-permit-scenario.sh
```

The applicant declares receipts per activity and signs one renewal. The development revision calculates Fresh Fish Retailer tax of ₱10,710.00 on ₱1,300,000.00 and Egg Dealer tax of ₱6,583.50 on ₱2,100,000.00. The revision carries five activity fees totaling ₱1,325.00 and assigns the ₱2,500.00 solid-waste charge to shared premises once. The eight lines add up to ₱21,118.50. The rehearsal checks one simulated payment, Bagisto order and invoice, Treasury receipt, and renewed permit listing both activities.

### Commission development renewal fees in Admin

Open **Permit Workflow → Fee rules editor → Renewal fee rules**. Choose a published staff workflow, edit the YAML schedules and fees, and enter sample gross receipts in pesos. The preview shows the applicable bands, formula rates, and itemized assessment. Publishing selects the reviewed revision for new submissions. Previously signed renewals keep their original revision and amounts.

```sh
PERMIT_RECORDING_PROFILE=renewal-fee-editor tests/e2e-pw/record-permit-scenario.sh
```

The Chromium profile previews and publishes the ₱21,118.50 paired revision, takes a signed renewal through release, then publishes a ₱250.00 increase in the shared premises fee. A new signed renewal uses ₱21,368.50 while the released renewal keeps its original amount. The profile runs in a disposable store with the live pilot inactive.

For Riverglen, start with an empty catalogue and commission its [development renewal schedule](tests/Fixtures/blank-store-commissioning/riverglen/renewal-fees.yaml) and permit artwork in Admin. The profile seeds a released prior permit for renewal intake. Chromium pays the five-line ₱9,600.00 assessment with simulated QR Ph, verifies the Bagisto invoice and Treasury receipt, and scans the released Riverglen permit. After a ₱250.00 change to the shared premises fee, a new signed renewal is approved for ₱9,850.00 while the released renewal keeps its pinned ₱9,600.00 assessment.

In **Commissioning guide → Renewal readiness**, check the selected fee revision, staff workflow, and permit template. Select the activities listed on the prior permit and choose **Check renewal coverage**. The guide identifies missing individual schedules or a missing activity group. The Riverglen rehearsal publishes two individual schedules without their group, follows the guide to the rules editor, then publishes the group and verifies coverage before submitting the renewal.

```sh
PERMIT_RECORDING_PROFILE=riverglen-renewal tests/e2e-pw/record-permit-scenario.sh
```

### Import a permit from the municipal register

In **Commissioning guide → Renewal readiness → Import prior permits**, upload a CSV with the header displayed on the screen. Use a municipal record reference and Lines of Business codes separated by `|`. Enter the customer email if known. Preview the matches and verify the record and any matched account before applying. Imports without a verified account go to **Pending matches**. When staff can identify the account, enter its verified email, review the match against the municipal record, and approve it to make the permit visible to that customer. The matched customer starts or resumes the signed renewal from **My applications → Imported prior permits**. The import stores prior permit evidence separately from permits issued by this app.

```sh
PERMIT_RECORDING_PROFILE=riverglen-prior-renewal tests/e2e-pw/record-permit-scenario.sh
```

The profile starts in a disposable clean store. One operator imports a CSV with a matched and an unmatched permit. A second operator resumes the pending queue, verifies the customer, and approves the match. **Recent match approvals** shows who imported the permit and who approved the match. The rehearsal checks customer isolation, duplicate import rejection, repeated approval, and draft reuse, then verifies the selected Riverglen revision through simulated QR Ph, receipt, and release. The live pilot stays inactive.

For a broader register, run the clean-store Riverglen profile below. It imports four permits across four classifications, with two matched and two pending accounts. The guide identifies an unscheduled commercial bank classification and a rural bank and Egg Dealer pair without a shared activity rule. The covered Fresh Fish Retailer and Egg Dealer pair checks out at ₱9,600.00 and keeps its pinned amount after the ₱9,850.00 replacement revision is selected. A separately imported rural bank permit checks out at ₱5,750.00 under the replacement revision. Both payments are simulated and the live pilot stays inactive. Under **Renewal readiness → Imported register fee coverage**, the profile confirms two affected permits out of four, including one pending match. It previews and publishes the missing commercial bank schedule and the rural bank and Egg Dealer activity group. The report then shows four covered permits, and the previously signed renewals retain their original fee pins.

```sh
PERMIT_RECORDING_PROFILE=riverglen-broader-renewal tests/e2e-pw/record-permit-scenario.sh
```

### Correct a signed renewal before QR Ph is issued

On an approved renewal assessment, staff can enter a reason and choose **Return renewal for correction**. The applicant reviews the change and signs again. The original signature and assessment stay in the record, the earlier unpaid Bagisto order is canceled, and its payment link returns HTTP 410. Staff review, verify, and approve the corrected assessment against the original fee revision before opening a new checkout.

When QR Ph instructions already exist, open **Permit Treasury** and choose **Reconcile original QR for correction**. The old QR is hidden from the applicant while Treasury checks it. A provider-confirmed payment proceeds to collection and official receipt. The correction can proceed to re-signing only after the provider explicitly confirms the original QR is closed and unpaid. Pending, partial, mismatched, or unavailable results keep replacement checkout blocked. The final-unpaid outcome is supported by the local simulator. The live client does not establish irreversible QR closure.

```sh
PERMIT_RECORDING_PROFILE=renewal-issued-qr tests/e2e-pw/record-permit-scenario.sh
```

The Chromium rehearsal checks confirmed, final-unpaid, and pending outcomes in separate disposable stores. It repeats the Treasury check and verifies that only explicit unpaid closure permits a replacement checkout. Captures and result files stay in separate folders for each outcome.

```sh
PERMIT_RECORDING_PROFILE=renewal-correction tests/e2e-pw/record-permit-scenario.sh
```

The Chromium case corrects Egg Dealer receipts from ₱2.1 million to ₱2 million after a replacement fee revision is published for new renewals. It checks that the original shared fee still applies and that the simulated payment and new Bagisto invoice equal ₱20,829.75.

### Correct a paid and receipted renewal in Treasury

In **Permit Treasury**, open a receipted renewal before permit authorization and record the corrected receipts for one activity with a reason. The correction uses the original pinned fee revision and records the revised calculation separately from the original assessment, payment, invoice, collection, and official receipt.

An increase can be confirmed through supplemental simulated QR Ph in the local store. A decrease goes to the Treasury review queue. Both cases hold permit release. Record a distinct supplemental official receipt to reconcile an increase and clear its hold. For a decrease, record a simulated credit or refund with a Treasury reference and the exact overpayment amount. The recorded decision clears the hold when the original collection minus the overpayment matches the revised assessment. This development flow makes no live payment or refund.

```sh
PERMIT_RECORDING_PROFILE=renewal-supplemental-receipt tests/e2e-pw/record-permit-scenario.sh
```

The Chromium profile reconciles the original ₱14,535.00 and the supplemental ₱630.00 to the revised ₱15,165.00. It retries the receipt request, releases the permit, checks both receipt references in the PDF, and opens public verification from the decoded QR.

Run the ₱630.00 Treasury decrease through simulated credit and refund in separate disposable stores:

```sh
PERMIT_RECORDING_PROFILE=renewal-treasury-decrease tests/e2e-pw/record-permit-scenario.sh
```

The Chromium profile checks that a wrong amount holds release, an identical retry records one decision, and the original Bagisto invoice and official receipt stay at ₱14,535.00. The revised amount reconciles to ₱13,905.00 and the released permit QR opens public verification.

## Browser rehearsals

Install the JavaScript dependencies and Chromium for Playwright:

```sh
npm install
npx playwright install chromium
```

The disposable browser runner verifies Admin publication and workflow pinning with simulated QR Ph. It copies catalogue and selected reference tables into a temporary MySQL database. It needs database creation and removal permissions and an available port at `127.0.0.1:8765`.

```sh
PERMIT_RECORDING_PROFILE=development tests/e2e-pw/record-permit-scenario.sh
PERMIT_RECORDING_PROFILE=commissioned tests/e2e-pw/record-permit-scenario.sh
PERMIT_RECORDING_PROFILE=staff tests/e2e-pw/record-permit-scenario.sh
PERMIT_RECORDING_PROFILE=staff-signed tests/e2e-pw/record-permit-scenario.sh
```

The signed staff profile requires the Fresh Fish Retailer and Egg Dealer SKUs in the copied catalogue. It imports and publishes the question workbook, signs an Egg Dealer application, and captures the applicant, assessment staff, Treasury and release screens with simulated payment. Set `PERMIT_RECORDING_DIR` to retain available recordings and PDFs at a chosen location.

To rehearse commissioning against a disposable Bagisto store with an empty product catalogue:

```sh
npm run build:workflow-editor
PERMIT_RECORDING_PROFILE=blank-store tests/e2e-pw/record-permit-scenario.sh
```

The [input manifest](tests/Fixtures/blank-store-commissioning/manifest.json) lists the prepared catalogue CSV, classification and question workbooks, development fee rules, published Ipil v3 YAML and permit artwork. The profile copies Bagisto schema and reference data, then imports the products through Admin. It uses Poppler's `pdftotext` and `pdftoppm` and ZBar's `zbarimg` to check the issued documents and QR. It saves the actor recordings, screenshots, receipt, permit and published YAML to `PERMIT_RECORDING_DIR` or a new temporary directory.

The browser run verifies the exact workflow hash, approval by three staff accounts, the ₱300.00 simulated QR Ph payment against the Bagisto invoice, both document downloads, public QR verification and denial of access from a different customer. It leaves the live store's pilot inactive.

To rehearse commissioning a second LGU with different fees and artwork, use the fictional [Riverglen profile](tests/Fixtures/blank-store-commissioning/riverglen/manifest.json):

```sh
PERMIT_RECORDING_PROFILE=riverglen tests/e2e-pw/record-permit-scenario.sh
```

The first application retains its ₱425.00 fee snapshot and hash after Admin selects the ₱575.00 replacement revision. A second submission pins the new revision. The first application completes simulated checkout and downloads both PDFs. The run verifies the issued Riverglen artwork hash, the matching official receipt reference on both documents and the permit QR. The profile leaves the live pilot inactive and writes its evidence to the local recording directory.

For the [operator handoff rehearsal](tests/Fixtures/blank-store-commissioning/operator-handoff/manifest.json), run:

```sh
PERMIT_RECORDING_PROFILE=operator-handoff tests/e2e-pw/record-permit-scenario.sh
```

From the commissioning guide, the profile uploads a classification workbook with an invalid status on row 2, verifies that the register stays empty, then previews and imports all 60 classifications using the corrected workbook. It checks fee, question and template publication and selection, and compares draft and published workflow settings. The profile stops after commissioning with the live pilot inactive. Screenshots and the recording stay in the local recording directory.

For the regular local `lgu.test` storefront, configure the local simulator and test staff as described in the [pilot runbook](INSTANT-CHECKOUT-PILOT.md), apply all migrations, then run:

```sh
node tests/e2e-pw/local-rehearsal.cjs all
```

Choose `self-service`, `office`, or `staff` instead of `all` to run one workflow. Every run uses ₱5.00 in simulated payment and verifies both PDF downloads. The command requires an inactive pilot and scopes temporary checkout settings to the test applicant. Cleanup runs on success, failure, or interruption, with a ten-minute expiry as a fallback. Synthetic application and document records remain in the local database. The command prints the path to the recordings, PDFs, and workflow references.

To replay the exact Admin-published Ipil staff workflow, run:

```sh
node tests/e2e-pw/local-rehearsal.cjs staff --ipil-v3
```

The municipality configured for local simulation must already have [the Ipil v3 YAML](app/Domain/BusinessPermits/Definitions/staff-permit.v3.yaml) published as `staff_permit` version 3. The run checks the published YAML against the repository copy and the recorded SHA-256, pins the test application to that definition, and verifies the version and hash through release. See `Result.json` alongside the two PDFs and recording. This staff rehearsal uses a test-applicant simulation scope and leaves the pilot inactive throughout.

## Code locations

- `app/Domain/BusinessPermits/` contains the permit workflows and the versioned YAML definitions under `Definitions/`.
- `app/Http/Controllers/Domain/BusinessPermits/` and `resources/views/business-permits/` contain the application interfaces.
- `app/Console/Commands/PermitLifecycleScenario.php` contains the rollback-only lifecycle scenario.
- `tests/e2e-pw/` contains the disposable browser scenarios and the local storefront rehearsal.
- `tests/Feature/` contains feature tests for the permit workflows.
