# Municipal Services

An application for browsing municipal services and processing business permit applications, from the initial application through payment, issuance, and public verification.

The current catalogue focuses on Mayor’s Permit fees organized by business classification. The included fee schedules and reference documents are development inputs; each municipality must review and configure its own fees, legal references, and procedures before use.

## Business permit workflow

1. An applicant selects a business classification and submits an application.
2. Municipal staff review the application and request corrections when needed.
3. An assessor prepares the assessment. Separate staff members verify and approve it.
4. The applicant pays the approved assessment using the available QR Ph payment flow. Staff reconcile the provider-confirmed payment and record the treasury collection.
5. The municipality enters the official receipt number from its printed receipt. Staff then authorize the permit, issue the document, and record its release.
6. Anyone with the permit’s verification link or QR code can check the released permit online.

The QR code printed on the permit is for public verification. QR Ph payment happens earlier in the application process. Receipt numbers are supplied by the municipality; the application does not generate them.

## Local development

The project uses PHP 8.4, Composer, MySQL, and Node.js. For this development installation, Laravel Herd serves the storefront at [lgu.test](http://lgu.test) and the staff administration area at [lgu.test/admin](http://lgu.test/admin).

Local configuration is stored in `.env`. On a fresh checkout, copy `.env.example` to `.env`, configure the application URL and a dedicated MySQL database, and install the project dependencies. Keep credentials and application keys out of version control. The database also needs the application’s migrations and required initial data before the storefront and workflow can be used.

The application URL is used in public verification links. Configure a URL that the intended audience can reach before issuing permits; a local `.test` address is only suitable for local development.

QR Ph integration is disabled by default in `.env.example`. The `XCHANGE_QR_*` settings configure the payment provider when enabled. Use the appropriate provider environment and account for the intended use, and never commit its credentials.

## Catalogue and reference materials

- [Mayor’s Permit fee workbook](resources/catalog/mayor-permit-fees.xlsx)
- [Reusable service catalogue template](resources/catalog/service-catalogue-template.xlsx)
- [Service catalogue example](resources/catalog/service-catalogue-example.xlsx)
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

## Recording the browser walkthrough

The browser scenario records the application, staff review, assessment, simulated payment, receipt, issuance, and public verification. It uses a temporary MySQL database and test accounts, and removes the temporary database when the script exits normally. It copies catalogue and selected reference tables from the configured local database.

Install the JavaScript dependencies and Chromium for Playwright, then run:

```sh
npm install
npx playwright install chromium
tests/e2e-pw/record-permit-scenario.sh
```

The script requires a local MySQL account with permission to create and drop databases, and port `127.0.0.1:8765` must be available. It uses simulated payment and test documents; no live payment is requested. The video path is printed as `VIDEO=...` and defaults to `/private/tmp/lgu-permit-recording`. Set `PERMIT_RECORDING_DIR` to choose another output directory.

## Code locations

- `app/Domain/BusinessPermits/` contains the permit workflows and the versioned application definition in `Definitions/application.v1.yaml`.
- `app/Http/Controllers/Domain/BusinessPermits/` and `resources/views/business-permits/` contain the application interfaces.
- `app/Console/Commands/PermitLifecycleScenario.php` contains the rollback-only lifecycle scenario.
- `tests/e2e-pw/` contains the browser recording scenario.
- `tests/Feature/` contains feature tests for the permit workflows.
