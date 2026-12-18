# Citizen permit journey compass

**Current milestone** — The Admin role commissioning rehearsal is complete and pushed. A clean Chromium store imported seven starter roles, assigned six staff accounts and Engineering membership, and completed the ₱925.00 Demolition Treasury handoff with simulated QR Ph. The rehearsal verified denied actions and checked who prepared, verified, approved, recovered, receipted, and released the permit. [Role commissioning rehearsal](https://github.com/3neti/lgu-storefront/commit/c23b9ee)

## Citizen journey

```text
Choose a commissioned service → Complete the application
  → Review the approved assessment → Pay via QR Ph
  → Download the official receipt → Download the released permit
```

New Business Permit applicants choose their lines of business, answer the applicable questions, and sign the paper-style application. Project permit applicants supply the commissioned documents for Engineering review. To renew a Business Permit, the applicant starts from the released permit in My Applications. The permit inbox shows assessment, receipt, and release updates.

## Verified milestones

| Area | What passed |
|---|---|
| Service-first storefront | New Business, Building, Excavation, and Demolition appeared in the same clean store. Visibility changes reached the homepage and My Applications. Existing applications kept their pins after a new fee revision was selected. |
| Assessment and fulfillment | Signed inputs, published rules, and approved amounts stayed traceable through simulated QR Ph, native Bagisto invoices, official receipts, and permit release. A second account could not download the applicant’s documents. [Four-service rehearsal](https://github.com/3neti/lgu-storefront/commit/11b8a34) |
| Renewal | The applicant renewed the Business Permit issued in the same store. The renewal carried forward the business details, stayed at ₱525.00 after a ₱575.00 revision was published, and reached release. The three project permits kept their pins. [Shared-store renewal](https://github.com/3neti/lgu-storefront/commit/efd4fe3) |
| Treasury reconciliation and recovery | Admin traced assessments, invoices, payments, receipts, and release. Chromium covered amount mismatches, missing invoices, and incomplete receipt groups through resolution and release. [Exception queue rehearsal](https://github.com/3neti/lgu-storefront/commit/eaaa15a) |
| Staff roles and Admin commissioning | The starter roles were imported and assigned in Bagisto Admin. Engineering, three assessment accounts, Treasury, and release carried out the handoff under custom roles. Out-of-role requests were denied, retries created no duplicates, and five earlier releases kept their records. [Admin commissioning rehearsal](https://github.com/3neti/lgu-storefront/commit/c23b9ee) |

## Pending items

| Item | Status |
|---|---|
| Reviewer evidence | The local reviewer kit includes the Admin role commissioning walkthrough, Chromium captures, and audit alongside the earlier walkthroughs. |
| Next development slice | Choose the next product or operational change after reviewing the commissioning evidence. The rehearsed role commissioning and Treasury handoff are complete. |
| Deployment commissioning | Each deploying LGU supplies its fee schedules, accounting and receipt rules, settlement settings, staff assignments, and issuance configuration. Development rehearsals continue with simulated QR Ph and the live pilot inactive. [Pilot runbook](INSTANT-CHECKOUT-PILOT.md) · [Sign-off packet](INSTANT-CHECKOUT-PILOT-SIGN-OFF.md) |

## Where to look

| Question | Source |
|---|---|
| Which services and questions are available? | Guided Commissioning, the Lines of Business register, and the selected question revision |
| Which step or decision comes next? | The pinned workflow YAML, office assignments, and recorded task evidence |
| What does the applicant owe? | The pinned fee revision and approved assessment |
| What is holding payment, receipt, or release? | Admin → Permit Treasury → Cross-service reconciliation and Treasury exceptions |
| Where does the applicant get updates and documents? | My Applications and the permit inbox |

See the [citizen journey plan](CITIZEN-PERMIT-JOURNEY-PLAN.md), [architecture](ARCHITECTURE.md), and [repeatable Chromium rehearsals](README.md) for implementation details.
