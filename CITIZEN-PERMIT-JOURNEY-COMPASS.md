# Citizen permit journey compass

**Status as of 15 December 2026:** Workbook import, revision publication, and published product-page questions are available. The next work is collecting answers on the product page and carrying them into the customer’s draft. See the [implementation plan](CITIZEN-PERMIT-JOURNEY-PLAN.md) for the details and acceptance cases.

## Start here

**Shop:** choose a Bagisto SKU, configure the service, then sign in or register.
**Apply:** open the draft in My Applications, review the paper-style form, sign and submit.
**Follow up:** use the Inbox to open the bill and QR Ph, download the official receipts, and receive the released permit.

| Decision | Where to look |
|---|---|
| Which questions does this SKU ask? | Published commissioning question revision and category/SKU assignments |
| Which answers or decisions are needed to advance? | Pinned workflow YAML and recorded task evidence |
| What does the applicant owe? | Pinned fee revision and approved assessment |
| Where is the next action or document? | My Applications and the customer Inbox |

## Current position and next slice

| Slice | Status | Proof |
|---|---|---|
| Foundations | Available | Bagisto catalogue and accounts, saved permit drafts, pinned workflows and fixed fees, QR Ph reconciliation, grouped Treasury receipts, permit PDF and public verification |
| Commissioned questions and product configuration | **In progress** | Admin can import, review, publish and select a revision from the [two-SKU workbook](resources/catalog/permit-question-catalogue-example.xlsx). Both product pages show the selected questions. Next, carry answers through guest sign-in into exactly one customer draft. |
| Paper-style form and signature pad | Planned | Review one filled application, block incomplete submission, and freeze signed evidence |
| Assessment handoff and customer Inbox | Planned | Actionable bill, receipt packet and released permit arrive once at the right milestones |
| Development rehearsal and municipal pilot | Planned | Simulated end-to-end acceptance, then sign-off and explicitly selected rollout |

**First check:** Two LOBs at one premises must share one floor-area answer when configured for premises scope. Confirm also that zero employees survives import, sign-in, draft and review as an answered field.

**Guardrails:** An approved amount stays frozen. A QR Ph payment stays one payment even when Treasury issues multiple ORs. Only provider-confirmed payment can advance collection. The applicant signature belongs to the submitted application. The permit’s QR opens public verification after release. Existing applications keep their pinned evidence.

## Reference points

- [Implementation plan](CITIZEN-PERMIT-JOURNEY-PLAN.md) describes delivery and verification in order.
- [Architecture](ARCHITECTURE.md) describes the current Bagisto, permit and settlement boundaries.
- [Pilot runbook](INSTANT-CHECKOUT-PILOT.md) and [sign-off packet](INSTANT-CHECKOUT-PILOT-SIGN-OFF.md) govern operational rollout.
