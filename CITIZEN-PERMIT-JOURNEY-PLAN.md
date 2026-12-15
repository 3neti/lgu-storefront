# Citizen permit journey implementation plan

**Status:** Proposed. **Baseline:** 15 December 2026. See the [implementation compass](CITIZEN-PERMIT-JOURNEY-COMPASS.md) for the current slice and decisions.

## Target experience

```mermaid
flowchart LR
    A[Browse Bagisto and choose a permit SKU] --> B[Configure the activity or premises]
    B --> C[Sign in or create an account]
    C --> D[My Applications shows the new draft]
    D --> E[Open the paper-style application and review answers]
    E --> F[Sign with the signature pad and submit]
    F --> G[Workflow resolves classification and assessment]
    G --> H[Inbox opens the assessment and QR Ph]
    H --> I[Provider confirms the exact payment]
    I --> J[Inbox delivers the official receipt packet]
    J --> K[Inbox delivers the released permit]
```

Start with new permits. Show renewal as unavailable online until renewal rules are commissioned. Apply the existing staff, office-coordination, and self-service controls through the published workflow chosen for each application.

## Design decisions

| Area | Decision |
|---|---|
| Bagisto | Use the storefront catalogue, product page, customer authentication and account navigation. One SKU starts a permit application. Additional LOBs can join the same application. |
| Questions | Import reusable question definitions and assignments alongside catalogue products. Bagisto presents the controls. The permit domain owns their validation, answers and submitted evidence. |
| Rules | A published question revision defines the applicable inputs. Workflow YAML refers to supported question keys, required facts and review triggers. The published fee revision determines how facts affect charges. |
| Payment | The frozen, approved assessment supplies the payable amount. Reuse the native Bagisto order handoff and invoice for the supported checkout path. The pre-payment Inbox item opens the itemized assessment and QR Ph payment action. |
| Documents | The applicant signs the application declaration. The Treasury receipt and the released business permit each follow their own workflow and download controls. |

### Commissioning data

Extend the [catalogue workbook](resources/catalog/service-catalogue-template.xlsx) with two sheets.

| Sheet | Suggested columns |
|---|---|
| Questions | Stable key, label, help text, input type, units, validation bounds, precision and display order |
| Question assignments | Question key, target type and key, application type, scope, requirement and optional supported condition |

Use the configured LGU baseline, the SKU’s explicitly assigned commissioning category, then its SKU override. Resolve the effective question set deterministically. Support whole numbers, fixed-precision decimal amounts, yes/no and bounded choices in the first release. Keep input type and scope stable for a given published question key. Changes that alter the meaning of a fact require a new key or an explicit versioned mapping.

Start with employee count, premises floor area in m², and altered premises. Treat zero, false and unanswered as distinct values. Offer defaults only for sample previews or where the commissioning rule expressly defines an answer the applicant can confirm. Ask shared premises questions once. Ask per-LOB questions only where the commissioned scope requires them. Flag contradictory assignments and unknown SKUs, categories, scopes, conditions, and fee/workflow references during import preview. Preview should show inherited questions, overrides and the effective result for each SKU. Save a reviewable draft, publish a revision, then select it explicitly for new submissions.

## Delivery slices

### 1. Commission and configure one product

Extend the workbook and its import preview. Use Fresh Fish Retailer and Egg Dealer to exercise a shared premises question and a SKU override. On a Bagisto product page, render the effective controls with a **Continue application** action. Use the SKU and answers to create a permit draft after authentication. Keep the initial assessment fixed fee while we verify the intake.

Use a short-lived server-side guest draft or equivalent opaque claim token. Keep declared values out of the sign-in redirect URL. On successful sign-in or registration, claim the draft once for that customer, then show it at the top of **My Applications**. Guests, expired claims and other customers must be unable to read or claim it. Preserve the existing catalogue entry while the new path is disabled.

**Accept when** the import previews both SKUs, the product controls match the selected revision, a guest keeps their answers through sign-in and registration, the draft appears exactly once, and another account cannot open it.

### 2. Render the paper-style application and capture the declaration

Use the legacy paper form as a field inventory and layout reference. Render a generic LGU application with sections for business and applicant identity, premises, one or more LOB rows, any applicable supporting documents, and the undertaking. Prefill previously entered answers. Make the mobile form and review screen usable with a keyboard as well as a pointer. Show missing answers next to their fields and link to each from the review screen. The server must run the same completeness checks before submission.

Add a signature pad with clear/redraw controls and review before submitting. Agree on the signatory wording, acceptable capture method and accessibility alternative with the LGU before production use. Store the applicant signature privately. Bind it to the exact declaration, attachment manifest if applicable, owning customer, acceptance timestamp, and the selected question, workflow and fee revisions. Persist the declaration and its digest in the same submission transaction. Use the pinned question definitions to interpret the draft and detect a withdrawn configuration before accepting it. Staff corrections preserve the original declaration. A correction requiring new applicant facts returns the application for amendment and another signed declaration.

**Accept when** missing required fields prevent submission, an answer of zero remains valid where allowed, both LOBs share the expected premises facts, and a saved signature cannot be reused with changed declaration data.

### 3. Hand off to assessment and QR Ph

Feed the pinned facts to the existing classification and workflow services. Run staff or office tasks when the published policy calls for them. Confirm the municipal charge classification before approval. Preserve the existing fixed-fee self-service path for commissioned cases.

Display the approved assessment as an itemized bill with a clear QR Ph action. Generate payment instructions from the approved assessment and current payment attempt, using the existing exact-amount and reconciliation controls. Continue using native Bagisto orders and invoice timing where already integrated. Add employee and floor-area pricing in its own gated slice after freezing the inputs, validating the authorized schedules and proving centavo calculations with datasets. A preview-only formula must never produce a payable amount.

**Accept when** changing a catalogue price or publishing new questions, fee rules or workflows cannot alter the submitted declaration or approved amount. Exercise staff review, Engineering exception and authorized self-service.

### 4. Deliver Inbox messages from committed workflow outcomes

Use a customer account Inbox plus a notification bell with the same unread count. The workflow selects supported milestone notifications. Domain events supply verified references. Record delivery through a durable transactional outbox or equivalent committed-event mechanism, with an idempotency key for application, message type and evidence revision. A retry may complete delivery without duplicating it. Apply customer ownership checks to Inbox entries, linked pages and downloads.

| Milestone | Inbox item and destination |
|---|---|
| Applicant correction requested | Open the relevant part of the application with the recorded reason |
| Assessment approved and payable | Open the approved itemized bill and current QR Ph payment action |
| Treasury receipt coverage complete | Download the OR or complete receipt packet |
| Permit released | Download the issued permit with its public verification QR |

The applicant’s Inbox remains useful if the Inbox worker is delayed because payment and downloads also remain available from the application status page. Keep any email or SMS channel as a later decision.

**Accept when** duplicate workflow events create one message, unread state is consistent, a pending or mismatched payment creates no receipt message, partial OR coverage creates no packet-ready message, and issuance alone creates no released-permit message.

### 5. Rehearse and commission

Extend the rollback-only lifecycle runner and disposable Chromium acceptance path. Run guest configuration → registration or sign-in → draft → incomplete submission guard → signed submission → approved assessment → one simulated QR Ph payment → two receipt groups → released permit. Verify the Inbox links, PDF contents, denied access for another customer, and public scan of the released permit QR. Repeat with a pending payment, a returned application, a replayed event and a delayed permit release after receipting. Check the existing fixed-fee staff, office and instant scenarios. Smoke-test sign-in continuity, the signature pad and PDF opening in Safari.

Keep the new journey disabled by default. Publish and select commissioning revisions in development. For live rollout, use the [pilot runbook](INSTANT-CHECKOUT-PILOT.md) and [sign-off packet](INSTANT-CHECKOUT-PILOT-SIGN-OFF.md) for the municipality’s workflow, intake and payment approvals.

## Evidence

- [BPLS application field conformance](../bpls-runtime/docs/product/IPIL_EXECUTABLE_BUSINESS_PERMIT_APPLICATION_V1_FIELD_CONFORMANCE.md) and [citizen submission action](../bpls-bagisto/app/Actions/SubmitCitizenPermitApplication.php) document the source-shaped paper form and frozen declaration.
- [Stash workflow completion listener](../stash/app/Listeners/WorkflowCompletedListener.php) and [database notification](../stash/app/Notifications/DocumentProcessedNotification.php) provide a pattern for milestone-triggered delivery.
- [Current permit form](resources/views/business-permits/form.blade.php), [workflow definitions](app/Domain/BusinessPermits/Definitions/), and [lifecycle runner](app/Console/Commands/PermitLifecycleScenario.php) anchor the implementation in the current LGU codebase.
