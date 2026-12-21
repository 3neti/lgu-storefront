# Architecture

This application provides a municipal services storefront and a business permit workflow. It uses an e-commerce catalogue to help applicants find services while keeping municipal assessment, payment reconciliation, treasury collection, and permit issuance in a separate application domain.

## Overview

```mermaid
flowchart LR
    Applicant --> Storefront[Municipal storefront and catalogue]
    Staff --> Admin[Municipal staff interfaces]
    Storefront --> Permits[Business permits domain]
    Admin --> Permits
    Permits --> Database[(Instance database)]
    Permits --> XChange[x-change partner API]
    XChange --> QR[QR Ph payment]
    Permits --> PDF[Permit PDF and verification QR]
    Public --> Verify[Public verification]
    Verify --> Permits
```

The application runs on PHP 8.4 and Laravel 13, with SQLite for fresh local bootstrap and MySQL or PostgreSQL for cloud deployments. Laravel Herd serves the current local development installation. Server-rendered views provide the municipal interfaces; the storefront and administration areas build on the existing commerce application.

## From approved assessment to released permit

```mermaid
flowchart LR
    A[Approved assessment snapshot] --> O[Bagisto order with approved charge lines]
    A --> Q[x-change QR Ph for the approved total]
    Q --> V{Exact provider confirmation}
    V -->|Pending or mismatch| H[Treasury review or payment hold]
    O --> I[Paid Bagisto invoice]
    V -->|Exact match| I
    I --> C[Treasury collection and receipt groups]
    C --> R[Official receipts]
    R --> P[Permit authorization and issuance]
    P --> M[PDF from selected artwork and issuance data]
    M --> D[Release to applicant and public QR verification]
```

The approved assessment supplies both the payable amount and the order lines. The [permit order workflow](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/PermitOrderWorkflow.php) creates native Bagisto orders and invoices through their repositories. Each order item retains its assessment-line link. Payment reconciliation uses the approved amount even if the catalogue price changes later.

## Commerce foundation: Bagisto

Bagisto is the e-commerce engine and application foundation. It supplies the catalogue, products, customer and administration infrastructure, and storefront extension points. Municipal services are presented through the catalogue; this project is concerned with services and digital documents rather than physical fulfillment.

The business permit domain owns the municipal process and its records. A catalogue price or commerce transaction is not a substitute for an approved assessment, a treasury collection, an official receipt, or an issued permit. See [`packages/Webkul/`](https://github.com/3neti/lgu-storefront/tree/main/packages/Webkul/) for the commerce packages and [`resources/catalog/`](https://github.com/3neti/lgu-storefront/tree/main/resources/catalog/) for the catalogue workbooks.

The project began with Bagisto 2.5.2; consult `composer.lock` and the installed packages when assessing specific dependency versions. The historical research in [`resources/reference/bagisto-research.md`](https://github.com/3neti/lgu-storefront/blob/main/resources/reference/bagisto-research.md) describes an earlier investigation and should not be treated as the current implementation specification.

## Business permit domain and workflow

The municipal implementation lives in [`app/Domain/BusinessPermits/`](https://github.com/3neti/lgu-storefront/tree/main/app/Domain/BusinessPermits/), with controllers in [`app/Http/Controllers/Domain/BusinessPermits/`](https://github.com/3neti/lgu-storefront/tree/main/app/Http/Controllers/Domain/BusinessPermits/) and views in [`resources/views/business-permits/`](https://github.com/3neti/lgu-storefront/tree/main/resources/views/business-permits/). This boundary is intended to make future package extraction possible, though the domain currently runs inside this application and uses its database, authentication, and views.

[Workflow comparison](https://github.com/3neti/lgu-storefront/blob/main/WORKFLOW-COMPARISON.md) records the earlier comparison with the legacy permitting project. The workflows below describe the implemented application.

The Stash project informed the workflow design. The permit application uses its own state machine and evidence checks. [`application.v1.yaml`](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/Definitions/application.v1.yaml) defines the applicant and staff review transitions. The [published lifecycle definitions](https://github.com/3neti/lgu-storefront/tree/main/app/Domain/BusinessPermits/Definitions/) describe the larger staff, office, and instant paths. The engine checks supported actions, assignments, transitions, reachability, completion, and required evidence. PHP services enforce the financial and authorization conditions under database transactions.

A submitted application with a published lifecycle pins the definition ID and hash. Commissioned applications also pin the effective fee rules and revision, and their activation when applicable. Task outcomes retain evidence references. In-flight and completed applications retain their pins when a replacement is activated.

```mermaid
flowchart TD
    A[Submit business details] --> B{Selected workflow}
    B -->|Self-service| S[System actor assesses and approves fixed fee]
    B -->|Staff review| R[Review application]
    B -->|Office coordination| O[Review and route required office work]
    R --> T[Prepare, verify and approve assessment]
    O --> E[Engineering site visit and outcome]
    E --> T
    S --> P[QR Ph payment and exact reconciliation]
    T --> P
    P --> C[Record Treasury collection and receipt]
    C --> D[Receipt available to applicant]
    D -->|Office certification required| F[Engineering certification]
    F --> I[Authorize, issue and release permit]
    D -->|Other paths| I
    I --> V[Applicant permit download and public verification]
```

Under staff review, preparation, verification, and approval require three distinct accounts. Self-service uses the authorized municipal system actor with a fixed fee and pinned authority. Engineering can correct the charge classification within the supported pinned rules while its task is open. The correction records the actor and reason, retains the citizen’s declaration, and feeds the revised amount into the assessment snapshot.

### Executing the published workflow

Stash informed the design of the transition runner. The permit domain turns supported YAML actions into tasks and advances the pinned workflow when those tasks record the required evidence. Roles and office assignments come from commissioning. For example, an office-coordination profile can wait for Engineering before assessment and again for certification after receipting. See the [Workflow YAML guide](https://lgu-storefront.readthedocs.io/en/latest/workflow-yaml/) for the profiles and publication steps.

### Commissioning and office assignment

Bagisto Admin maintains office master data, staff memberships, delegation, and role assignments. Starter imports preview offices and Bagisto role templates before import. Office tasks go to eligible members, an authorized delegate when the office is unstaffed, or a hold when neither is available. Reassignments are explicit and recorded.

The commissioning editor resolves fee rules from municipality defaults, an explicit commissioning category, and SKU overrides. The current guided editor supports one category, up to two SKUs, fixed fees, explicit no-charge outcomes, and the altered-premises Engineering exception. Publishing rules and YAML is separate from selecting a staffing profile or activating a pilot. Staffing selection is explicit. The supported paths are self-service and independent staff review, including office coordination.

Pilot readiness evaluates the selected revision, workflow definitions, office assignment, independent assessment staffing, and automatic checkout configuration. A pilot can expire or be deactivated for new submissions while preserving its record and the evidence already pinned to existing applications.

## Settlement and QR Ph: x-change

x-change is the settlement operating system used through its partner API. It runs separately from this application; this repository contains an HTTP client, not an embedded x-change installation.

[`XChangePartnerClient`](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/XChangePartnerClient.php) authenticates with OAuth client credentials, issues a payable Pay Code, requests a payment attempt and QR Ph image, and inquires about collection status. It checks the returned reference, currency, amount, QR payload, and other response fields. [`PaymentWorkflow`](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/PaymentWorkflow.php) connects those operations to the approved assessment and reconciliation process. Provider confirmation must match the amount in the approved assessment before Treasury records collection. Staff enter the municipality’s receipt number manually. The applicant can download a PDF copy of the recorded receipt while permit certification or issuance is pending. In self-service, fulfillment allocates a number atomically from preassigned municipal stock and renders both documents. `permits:reconcile-instant` processes eligible instant checkouts and supports retries. Missing stock or fulfillment errors leave the case pending for follow-up.

Configuration uses the `XCHANGE_QR_*` environment variables, with integration disabled by default in `.env.example`. Credentials belong in environment configuration and must not be committed. The permit's printed QR is a public verification link, not a payment QR.

## Treasury collection and official receipts

The [Treasury workflow](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/TreasuryWorkflow.php) records a confirmed collection and allocates it across the receipt groups established by the approved charges. An authorized Treasury officer records the municipality’s receipt number and date for each group. In self-service, preassigned municipal stock supplies the number. Permit release requires complete receipt coverage.

The [reconciliation report](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/PermitReconciliationReport.php) connects the assessment revision, QR Ph status, Bagisto invoice, receipt groups, and release. Treasury exceptions surfaces payment evidence mismatches, missing invoices, and incomplete receipt groups. The Bagisto invoice records the sale. The official receipts record Treasury collection.

## Permit documents and PDF technology

The EMS ballot template informed the permit mail-merge workflow. Staff can publish background artwork, a field map, and a signature in Bagisto Admin. The permit renderer merges those inputs with the issuance data when a published template is selected. The built-in layout renders a Blade template to PDF with `barryvdh/laravel-dompdf`.

[`PermitIssuanceWorkflow`](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/PermitIssuanceWorkflow.php) combines approved permit data, municipal signatory and validity details, template settings, and a verification QR in [`official-permit.blade.php`](https://github.com/3neti/lgu-storefront/blob/main/resources/views/business-permits/official-permit.blade.php). It stores a template snapshot and the generated PDF with hashes. Issued content can therefore be checked against the recorded snapshot; changing a template later does not rewrite an already issued document. These hashes are integrity checks, not digital signatures.

For custom artwork, [PermitPdfMerge](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/PermitPdfMerge.php) uses mPDF and FPDI to import the selected background and place the issuance data according to its field map. The merge can include signature artwork, official receipt references, and a public verification QR. Following the EMS approach, staff can preview the artwork, placement, and sample data together before publishing a template.

[`PublicPermitVerification`](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/PublicPermitVerification.php) checks the recorded evidence and serves limited permit information only after release. The verification URL is embedded at issuance using the configured application URL, so that URL needs to be reachable by the intended audience. Date status describes the validity period; it is not a complete revocation system.

## Testing and local simulation

| Entry point | Data boundary | Coverage |
|---|---|---|
| `php artisan permits:scenario --no-interaction` | Rolls back synthetic database changes | Lifecycle and workflow evidence. Options include `--office`, `--instant`, `--self-service`, and `--commissioned`. |
| `tests/e2e-pw/record-permit-scenario.sh` | Disposable MySQL database | Admin publication and exact definition pinning, simulated payment, and document access. |
| `node tests/e2e-pw/local-rehearsal.cjs all` | Regular local `lgu.test` database and a synthetic applicant per run | Self-service, office, and staff paths at ₱5.00 with both PDF downloads. Test records are retained. |

[`LocalPermitSimulation`](https://github.com/3neti/lgu-storefront/blob/main/app/Domain/BusinessPermits/LocalPermitSimulation.php) is opt-in and limited to the local `lgu.test` storefront. It supports the configured development revision and a scoped staff test applicant. The local runner requires an inactive pilot, restricts temporary activation or staff scope to its test applicant, and cleans up on success, failure, or interruption. The scopes expire after ten minutes. Payment is simulated without contacting x-change.

See the [README](https://github.com/3neti/lgu-storefront/blob/main/README.md) for commands and the [pilot runbook](https://github.com/3neti/lgu-storefront/blob/main/INSTANT-CHECKOUT-PILOT.md) for configuration. Reference materials and workbooks support development and require municipal validation before use.
