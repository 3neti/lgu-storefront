# Architecture

This application provides a municipal services storefront and a business permit workflow. It uses an e-commerce catalogue to help applicants find services while keeping municipal assessment, payment reconciliation, treasury collection, and permit issuance in a separate application domain.

## Overview

```mermaid
flowchart LR
    Applicant --> Storefront[Municipal storefront and catalogue]
    Staff --> Admin[Municipal staff interfaces]
    Storefront --> Permits[Business permits domain]
    Admin --> Permits
    Permits --> Database[(MySQL)]
    Permits --> XChange[x-change partner API]
    XChange --> QR[QR Ph payment]
    Permits --> PDF[Permit PDF and verification QR]
    Public --> Verify[Public verification]
    Verify --> Permits
```

The application runs on PHP 8.4 and Laravel 13, with MySQL for persistence. Laravel Herd serves the current local development installation. Server-rendered views provide the municipal interfaces; the storefront and administration areas build on the existing commerce application.

## Commerce foundation: Bagisto

Bagisto is the e-commerce engine and application foundation. It supplies the catalogue, products, customer and administration infrastructure, and storefront extension points. Municipal services are presented through the catalogue; this project is concerned with services and digital documents rather than physical fulfillment.

The business permit domain owns the municipal process and its records. A catalogue price or commerce transaction is not a substitute for an approved assessment, a treasury collection, an official receipt, or an issued permit. See [`packages/Webkul/`](packages/Webkul/) for the commerce packages and [`resources/catalog/`](resources/catalog/) for the catalogue workbooks.

The project began with Bagisto 2.5.2; consult `composer.lock` and the installed packages when assessing specific dependency versions. The historical research in [`resources/reference/bagisto-research.md`](resources/reference/bagisto-research.md) describes an earlier investigation and should not be treated as the current implementation specification.

## Business permit domain and workflow

The municipal implementation lives in [`app/Domain/BusinessPermits/`](app/Domain/BusinessPermits/), with controllers in [`app/Http/Controllers/Domain/BusinessPermits/`](app/Http/Controllers/Domain/BusinessPermits/) and views in [`resources/views/business-permits/`](resources/views/business-permits/). This boundary is intended to make future package extraction possible, though the domain currently runs inside this application and uses its database, authentication, and views.

See [the workflow comparison and office coordination design](WORKFLOW-COMPARISON.md) for the current process, the `bpls-runtime` reference, and the proposed routing, payment-order, and certification stages.

The workflow design was informed by the Stash project at `/Users/rli/PhpstormProjects/stash`. Stash uses Laravel Workflow for durable document processing; the permit workflow here is a separate, application-specific state machine, not an installation of Stash's workflow engine. The application review states and allowed transitions are defined in [`application.v1.yaml`](app/Domain/BusinessPermits/Definitions/application.v1.yaml). Each application records its definition version and hash, and transition events record the actor and change. The definition is validated and transitions run under database transactions and row locks.

The YAML definition currently covers application submission and staff review. Assessment, payment, treasury, issuance, and release have their own PHP workflow classes and checks; changing the YAML alone does not redefine those later stages.

```text
Draft → Submitted → Under review → Reviewed
                         ↓              ↓
                 Changes requested   Assessment → Verification → Approval
                         ↓              → Payment → Collection and receipt
                    Submitted           → Authorization → Issuance → Release
                                        → Public verification
```

An assessor prepares an assessment with source references. Submission captures a hashed snapshot; verification and approval require different staff accounts from the preparer and from each other. Payment depends on the approved snapshot. Collection, the municipality-entered official receipt number, authorization, issuance, and release are distinct actions.

## Settlement and QR Ph: x-change

x-change is the settlement operating system used through its partner API. It runs separately from this application; this repository contains an HTTP client, not an embedded x-change installation. The local source project is `/Users/rli/PhpstormProjects/packages/x-change`.

[`XChangePartnerClient`](app/Domain/BusinessPermits/XChangePartnerClient.php) authenticates with OAuth client credentials, issues a payable Pay Code, requests a payment attempt and QR Ph image, and inquires about collection status. It checks the returned reference, currency, amount, QR payload, and other response fields. [`PaymentWorkflow`](app/Domain/BusinessPermits/PaymentWorkflow.php) connects those operations to the approved assessment and reconciliation process. Provider confirmation precedes treasury collection; the municipality records the number from its printed official receipt separately.

Configuration uses the `XCHANGE_QR_*` environment variables, with integration disabled by default in `.env.example`. Credentials belong in environment configuration and must not be committed. The permit's printed QR is a public verification link, not a payment QR.

## Permit documents and PDF technology

EMS (`/Users/rli/PhpstormProjects/ems`) is a reference project for document generation, including PDF-based rendering using `pdf-lib`. Its approach is useful background for future template or PDF-merge work. The current business permit implementation does not use EMS's renderer or merge existing PDFs: it renders a Blade template to PDF with `barryvdh/laravel-dompdf`.

[`PermitIssuanceWorkflow`](app/Domain/BusinessPermits/PermitIssuanceWorkflow.php) combines approved permit data, municipal signatory and validity details, template settings, and a verification QR in [`official-permit.blade.php`](resources/views/business-permits/official-permit.blade.php). It stores a template snapshot and the generated PDF with hashes. Issued content can therefore be checked against the recorded snapshot; changing a template later does not rewrite an already issued document. These hashes are integrity checks, not digital signatures.

[`PublicPermitVerification`](app/Domain/BusinessPermits/PublicPermitVerification.php) checks the recorded evidence and serves limited permit information only after release. The verification URL is embedded at issuance using the configured application URL, so that URL needs to be reachable by the intended audience. Date status describes the validity period; it is not a complete revocation system.

## Verification and reference material

The rollback-only command `php artisan permits:scenario --no-interaction` exercises the lifecycle using synthetic records and simulated payment. The browser recording scenario in [`tests/e2e-pw/`](tests/e2e-pw/) uses a temporary database and simulated payment. Feature tests under [`tests/Feature/`](tests/Feature/) cover individual workflow boundaries. See the [README](README.md) for local usage.

The workbooks and source documents under [`resources/catalog/`](resources/catalog/) and [`resources/reference/`](resources/reference/) support catalogue preparation and development. Municipalities must validate their own applicable ordinances, fees, procedures, and authority before operational use.
