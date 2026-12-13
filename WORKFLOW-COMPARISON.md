# Business permit workflows and office coordination

This document compares the implementation in this repository with the separate `bpls-runtime` project and records a proposed extension. The proposed workflow below is a design, not a claim that the additional stages have already been implemented.

## Current workflow

```text
Catalogue classification → Application draft → Submit → Staff review
                                  ↑                    │
                                  └── Changes requested┘ (resubmit)

Reviewed → Assessment preparation → Verification → Approval
         → Payment request → Applicant obtains QR Ph → Provider confirmation
         → Treasury collection → Record municipality's official receipt number
         → Permit authorization → Issue PDF → Record release → Public verification
```

Application review transitions are defined in `app/Domain/BusinessPermits/Definitions/application.v1.yaml`; the remaining steps have separate PHP workflow services. Assessment preparation, verification, and approval require three different staff accounts. Approved amounts are protected by a snapshot. Collection requires a matching, fully provider-confirmed payment. The receipt number is entered from the municipality's printed receipt. The verification QR on the permit is not a payment QR.

## `bpls-runtime` workflow

The documented ordinary path in `/Users/rli/PhpstormProjects/bpls-runtime` is:

```text
Lodged application → BPLO routing determination
    → Selected office work → Office payment orders
    → Assessment officer consolidates charges → Assessment slip
    → Treasury counter-check → Treasurer approval / return for correction
    → Payment schedule → Payment → Collection → Official receipt groups
    → Routed-office post-payment certifications
    → Permit readiness and remaining authority checks → Permit release
```

Routing records the selected office, context, reason, and required work. Payment orders are linked to selected work, and issued charges are consolidated into an assessment. Post-payment tasks bind offices to the relevant payment and receipt evidence. The reviewed implementation's ordinary post-payment certification path is restricted to acceptance testing; it is not proof of production certification authority. Quarterly schedule amounts and rules remain unresolved municipal fiscal decisions in that project.

Sources: `docs/implementation/BPLO_ROUTING_PAYMENT_ORDER_ASSESSMENT_V1_BOARD_PACKET_2026-09-02.md`, `docs/implementation/GATE9_POST_PAYMENT_CERTIFICATION_CORRECTION.md`, `docs/architecture/QUARTERLY_PAYMENT_OPERATIONAL_EVIDENCE.md`, and `app/Actions/RecordBploRoutingDetermination.php` in `bpls-runtime`.

## Comparison

| Concern | Current application | `bpls-runtime` |
| --- | --- | --- |
| Routing | General staff review | Explicit BPLO determination of concerned-office work |
| Office charges | Assessor enters lines and source references | Routed offices issue payment orders; the assessor consolidates them |
| Assessment decision | Three independent preparer, verifier, and approver accounts | Counter-check and Treasurer approval or return |
| Payment | Approved amount and QR Ph through x-change | Payment schedule, collection, and QR Ph paths |
| Receipts | One manually entered receipt per collection | Manually numbered receipt groups and allocations |
| Post-payment office action | General requirements confirmation at authorization | Per-office certification bound to payment and receipt evidence; examined ordinary path is UAT-scoped |
| Permit | Authorization, issued PDF, release, public verification | Readiness and authority gates with separate release paths |

## Proposed office model

Offices are municipal domain entities, not catalogue products, product categories, or Bagisto roles. A municipality needs stable office identities, names, active status, and explicit staff memberships. A staff member may belong to more than one office. Preserve the office name and relevant authority as snapshots on historical work so later renaming or deactivation does not rewrite history.

Use Bagisto's existing admin accounts and permissions as the authentication and broad access layer. Add municipal office memberships and action-specific authority in the permit domain; a staff account's general admin permission alone must not authorize another office's payment order or certification. BPLO routing authority should likewise be explicit. The municipality must assign these authorities; do not infer them from the selected catalogue classification.

## Proposed workflow

```text
Application reviewed
    → BPLO records context and routes required work to selected offices
    → Each selected office issues its payment order, or records an explicit no-charge outcome
    → Assessor consolidates the final office outcomes into an assessment
    → Independent verification and approval
    → QR Ph payment and provider-confirmed collection
    → Municipality records official receipt
    → Each required office records its post-payment certification
    → Authorization → Issue permit → Record release → Public verification
```

An office's certification should be bound to the routed work, final order or no-charge decision, approved assessment, collection, and recorded receipt. A certification is evidence of the office's recorded result; its legal effect and signatory authority must be defined by the municipality. Rejected or unresolved certifications must not unlock issuance.

### Versioned definition

Keep the existing `application.v1.yaml` unchanged: existing applications pin its hash. Add a separately versioned office-work definition and pin its version and content hash to each new routing record. The following illustrates the intended states; it is not executable configuration:

```yaml
workflow: business_permit_office_work
version: 1
states:
  routed: {}
  order_issued: {}
  no_charge: {}
  awaiting_certification: {}
  certified: {}
  returned: {}
transitions:
  issue_order: {from: [routed], to: order_issued}
  record_no_charge: {from: [routed], to: no_charge}
  request_certification: {from: [order_issued, no_charge], to: awaiting_certification}
  certify: {from: [awaiting_certification], to: certified}
  return_for_action: {from: [awaiting_certification], to: returned}
```

The transition definition must be validated against the domain's supported actions. Payment and assessment invariants remain enforced in code; YAML must not grant authority or bypass evidence checks. A returned office result requires an explicitly designed correction path rather than silently changing a financial snapshot.

### Financial and operational boundaries

- BPLO must record the reason and required work for each selected office; do not automatically route based only on a product or classification.
- Office orders need stable identities, issuer, timestamp, immutable charge lines, and an explicit correction/supersession policy. Assessment consolidation must include each eligible active order exactly once and retain its source identity in the approved snapshot.
- The current application supports a single recorded receipt for a collection. Bind certification to that receipt and the approved charge evidence only where that is the municipality's accepted practice; do not claim office-specific receipt allocations until those are modeled and reconciled.
- Lock the application and related records consistently in transactions when routing, consolidating, certifying, and authorizing. Recheck current office membership, work assignment, assessment, and payment evidence at the time of each action.
- New requirements must not silently invalidate or rewrite existing approved assessments, payments, receipts, or released permits. Pin a workflow version for new applications and define a separate migration or explicit grandfathering policy for in-flight applications before activation.
- Office routing, orders, certifications, and blocked authorization need usable staff interfaces and audit history. The lifecycle runner should exercise both the successful path and failures for wrong-office actors, missing orders or certifications, duplicate consolidation, and payment/receipt mismatches, and must continue to roll back synthetic data.
