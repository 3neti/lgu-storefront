# Citizen permit journey compass

**Status as of 15 December 2026:** Workbook publication and product-to-draft intake are available for the two example SKUs. The paper-style review and signature pad are available for question-based drafts. See the [implementation plan](CITIZEN-PERMIT-JOURNEY-PLAN.md) for the details and acceptance cases.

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
| Commissioned questions and product configuration | **Available for the two example SKUs** | Admin selects a published revision. Product-page answers carry through sign-in into one owned draft in My Applications. |
| Paper-style form and signature pad | Available for question-based drafts | Review prefilled answers, block incomplete submission, and freeze the signed declaration |
| Assessment handoff and customer Inbox | Available | Committed assessment, complete receipt packet, and released permit appear once, with independent read status for each update |
| Development rehearsal and municipal pilot | Planned | Simulated end-to-end acceptance, then sign-off and explicitly selected rollout |

**First check:** Two LOBs at one premises must share one floor-area answer when configured for premises scope. Confirm also that zero employees survives import, sign-in, draft and review as an answered field.

**Guardrails:** An approved amount stays frozen. A QR Ph payment stays one payment even when Treasury issues multiple ORs. Only provider-confirmed payment can advance collection. The applicant signature belongs to the submitted application. The permit’s QR opens public verification after release. Existing applications keep their pinned evidence.

## Reference points

- [Implementation plan](CITIZEN-PERMIT-JOURNEY-PLAN.md) describes delivery and verification in order.
- [Architecture](ARCHITECTURE.md) describes the current Bagisto, permit and settlement boundaries.
- [Pilot runbook](INSTANT-CHECKOUT-PILOT.md) and [sign-off packet](INSTANT-CHECKOUT-PILOT-SIGN-OFF.md) govern operational rollout.
