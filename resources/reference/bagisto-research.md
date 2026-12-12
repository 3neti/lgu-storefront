# Bagisto research for LGU development

Research date: 2026-12-13. This is a guide to sources and decisions, not an implementation or an assertion of current municipal policy. The local project is a substantial body of work; this index selects entry points and does not claim to reproduce or independently validate every document or test.

## Findings and direction

Bagisto is a complete Laravel application extended through packages and themes, not merely a library to install into an arbitrary Laravel starter. Its 2.5 line uses Laravel 13 and PHP 8.4. This project currently has Laravel 13.46.0 and Inertia 3.8.0, but matching framework majors do not prove dependency, database, authentication, frontend or operational compatibility. Official GitHub releases listed 2.5.2 as latest on the research date; pin and verify a release when beginning a proof. The local experiment used **2.5.0-beta4 with isolated adaptations**, so its results do not establish compatibility with 2.5.2.

The prior project's intended boundary is useful: Bagisto maintains a commerce catalog and order representation; the municipal domain owns legal applicability, calculations, approved assessments, payment schedules, collections, official receipts and permit authorization and release. This is a proposal for this application, not a decision that government obligations are ordinary retail sales. A Bagisto invoice is not an AF No. 51 official receipt.

Virtual products suit services or non-shipped charges; downloadable products suit actual files, with account and download entitlement behavior. Neither by itself models statutory assessment, treasury collection or government issuance. A permit can be a controlled municipal document even if eventually downloadable; do not equate payment, Bagisto invoice, downloadable entitlement and legal permit release. Virtual products still have inventory behavior; confirm configuration and test no-shipping checkout rather than assume all commerce assumptions disappear.

## Local evidence and navigation

Root: `/Users/rli/PhpstormProjects/bpls-bagisto`. This is an existing separate project and its contents may change. Read it in place; do not copy credentials, environment files, uploaded private documents, databases, dependencies or caches.

| Source relative to root | What it provides | Qualification |
| --- | --- | --- |
| `docs/agents/BAGISTO_BPLS_COMPASS.md` | Current starting point, dated proof updates and release gates | Read newest entries first; historical entries can be superseded. |
| `docs/productization/BAGISTO_BPLS_IMPLEMENTATION_PLAN.md` | Proposed ownership, catalog, pricing, order, payment and release gates | Designed for the prior BPLS system; adapt rather than assume it exists here. |
| `compatibility/README.md` | Beta4 dependency, boot, migration and order experiments; reproduction context | Proof-only isolated environment, not production instructions. |
| `compatibility/MERGE_GATE_REVIEW_20260927.md` | Bounded evidence and HOLD decision | Later dated notes supersede earlier status descriptions. |
| `docs/architecture/ARCHITECTURE_OVERVIEW.md`, `INTEGRATION_ARCHITECTURE.md`, `DOMAIN_MODEL.md`, `DATA_ARCHITECTURE.md` | Prior municipal application boundaries, data and integrations | Earlier proposals, not proof of this app's present architecture. |
| `docs/architecture/ARCHITECTURE_DECISION_REGISTER.md`, `ACTUAL_ASSESSMENT_PARITY.md` | Decisions and assessment parity context | Check dates and referenced evidence. |
| `docs/discovery/` and `docs/sources/SOURCE_REGISTER.md` | Lifecycle discovery, capability gaps and source provenance | Operational evidence and legal authority must be distinguished. |
| `docs/sources/operational/`, `docs/sources/legislation/`, `docs/sources/contractual/` | Workflow evidence and source descriptions | Relevant source PDFs also live in this repository's `resources/reference/`. |
| `docs/productization/IPIL_PRICING_STRUCTURE_V1_*`, `IPIL_RENEWAL_V1_7_*` | Pricing and renewal analysis and evidence | Prior project-specific findings; confirm against the ordinance and approved practice. |
| `docs/implementation/FINANCIAL_CALIBRATION_SUITE.md`, `PRODUCTION_FINANCIAL_FORMULA_RECONCILIATION.md` | Financial examples and reconciliation work | Examples are not independently approved tariff rules. |
| `compatibility/bagisto-beta4/`, `compatibility/Isolation/` | Pinned beta source and experimental adapters | Inspect selectively; not a clean release branch or a dependency to copy wholesale. |

The proof reports combined migrations and a native order created from frozen assessment lines on an isolated MySQL database. It also reports that normal virtual cart validation reprices to current catalog values. Thus a normal cart is not evidence of immutable municipal pricing. Subsequent work reports a bounded canonical lifecycle and separate mirror states, same-schedule two-worker contention, and a limited browser coexistence pass. The latest merge review remains **HOLD**: dependency and patch audit, production operations, target data/authority review, full workflow browser acceptance and a reproducible reviewed integration packet remain open. These are reported results, not tests rerun in this research.

## Integration choices to evaluate

1. **Bagisto-based application:** adopt a pinned Bagisto application as the foundation and add municipal functionality as packages or a clearly isolated domain. This follows Bagisto's distribution model but requires integrating the existing Laravel/Inertia starter's authentication, routes, UI and application code.
2. **Embedded coexistence:** retain this application and integrate Bagisto packages/providers using a documented compatibility layer. The prior proof shows this can be investigated, not that it is supported or ready. Explicitly examine shared table names (`roles`, `notifications` in the prior proof), providers, global bindings, route names, assets, guards, migrations and upgrades.
3. **Private companion:** keep Bagisto as a separate application and integrate through an explicit API/event boundary. This reduces shared-runtime collisions but introduces identity, deployment, availability, synchronization and reconciliation costs. The official API is a separate package and its version must match the Bagisto release.

Evaluate these against a small isolated proof before choosing. Compare exact dependencies and license obligations, operational cost, source-of-truth ownership, transaction boundaries, failure handling, upgrade path, accessibility and security. Do not replace the current application's dependencies or schema during research.

## Proposed acceptance questions

- Define one authority for each charge, assessment, payment, receipt and permit; retain effective dates, legal sources, required inputs, rounding, per-line-of-business applicability and immutable revisions.
- Prove a frozen assessment survives catalog edits, retries and concurrent requests; use stable IDs and an idempotent order link. Prevent discounts, tax, shipping and cart repricing from changing authoritative obligations.
- Distinguish payment initiation, verified collection, official receipt, authorization, issuance and release. Specify signed callbacks, replay protection, reconciliation, reversals and correction authority. An outbox can synchronize after commit, with retries and observable failures.
- Test virtual-only and any downloadable flows, access to private files, account ownership, storage and revocation. Avoid treating a download as automatic legal issuance.
- Test authentication and authorization, routes, UI and asset coexistence, migrations and rollback using disposable representative databases, plus complete desktop/mobile workflows and queue/scheduler recovery. Test the exact chosen stable version; beta evidence is not a substitute.
- Reconcile the two newly supplied assessment PDFs with the ordinance and validated LGU practice before deriving rates. Do not infer legal currentness from an archived PDF alone.

## Official sources

- [Bagisto developer portal](https://devdocs.bagisto.com/) — architecture, packages, themes, events, payment methods and APIs.
- [Package development](https://devdocs.bagisto.com/package-development/getting-started) — extension structure and registration; examples target 2.5.
- [Official releases](https://github.com/bagisto/bagisto/releases) and [2.5 upgrade guide](https://github.com/bagisto/bagisto/blob/2.5/UPGRADE.md) — pin a tag and review changes.
- [Virtual products](https://docs.bagisto.com/product-types/virtual-product.html) and [downloadable products](https://docs.bagisto.com/product-types/downloadable-product.html) — non-shipping behavior and limitations.
- [Bagisto API repository](https://github.com/bagisto/bagisto-api) — separate REST/GraphQL integration package; check release compatibility.
- [Installation and operational commands](https://devdocs.bagisto.com/advanced/artisan-commands.html) — **`bagisto:install` wipes the database**; use only on an explicitly disposable fresh installation, never against this application's existing data.
- [Official Bagisto agent skills](https://devdocs.bagisto.com/getting-started/skills) — available for future package development; assess and install separately if needed.
