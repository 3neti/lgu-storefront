# Operator Handbook

Use this handbook to take a **staff-reviewed New Business Permit** from submission through release. Start with a commissioned store. [Guided Commissioning](operating.md) covers the catalogue, questions, fee revision, roles, workflow, and template selection.

Staff sign in to Bagisto Admin with their assigned accounts. Use the [Admin navigation guide](admin-navigation.md#daily-permit-operations) to find each queue and its required permissions. The applicant signs in to the storefront. Search by business name and check the classification before acting. If the expected action is missing, check the case status and your role or office membership with the commissioning operator.

```mermaid
flowchart LR
    A[Applicant submits] --> B[BPLO reviews]
    B --> C[Preparer submits assessment]
    C --> D[Verifier checks snapshot]
    D --> E[Approver approves and prepares payment]
    E --> F[Applicant pays by QR Ph]
    F --> G[Treasury records collection and receipts]
    G --> H[Permit officer authorizes, issues and releases]
    G --> R[Applicant downloads receipt]
    H --> P[Applicant downloads permit]
```

The screenshots below show action panels from a disposable staff-reviewed rehearsal with a ₱300.00 sample assessment. Staff with narrower permissions may see fewer actions.

See [Workflow YAML](workflow-yaml.md) to connect these handoffs to the staff-reviewed definition and understand when a different profile applies.

## 1. Applicant · Submit the application

- **Where to go** — On the storefront, open **New Business Permit**. Choose the business classification, select **Continue to questions**, then **Continue application** and sign in or register. Open the draft in **My Applications**.
- **Check** — Review the business and owner details, classification, all required answers, and any required supporting documents.
- **Act** — Fill in the application and select **Save draft**, then **Review and sign**. Confirm the declaration, sign in the signature pad, and choose **Sign and submit**.
- **Handoff** — The application enters staff review. Check **My Applications** and the applicant inbox for changes and payment notices.

## 2. BPLO reviewer · Review the submission

- **Queue** — In the Admin permit workspace, open **Applications**, or follow **Applications awaiting review** on the dashboard. Find the business row and click **Review**.
- **Check** — Read the signed declaration, classification, answers, attached documents, and activity history. Check the requirements relevant to this application.
- **Act** — Select **Start review**. Use **Complete review** when the submission can proceed. If the applicant must correct something, enter a specific **Review note** and select **Request changes**. The applicant can see the note.
- **Handoff** — Standard staff review sends a completed case to **Assessments**. If the published workflow calls for office work, the case waits for that work first.

![Review actions panel with Start review](assets/operator-handbook/start-review.webp)

*Open the submitted application and choose **Start review** to take it into review.*

![Review note with Request changes and Complete review buttons](assets/operator-handbook/complete-review.webp)

*Use **Complete review** when the application can proceed. To return it, enter a specific note and choose **Request changes**.*

## 3. Assessment preparer · Submit a draft

- **Queue** — Open **Assessments**. Choose **Start assessment** for a new case or **Open** for an existing draft.
- **Check** — Confirm the classification, signed inputs, each charge and its source reference, receipt group, and the draft total. Add or correct a draft charge only with the applicable authority. Check the group before locking a charge that needs a separate receipt.
- **Act** — Click **Submit and lock for verification**.
- **Handoff** — The assessment is submitted for verification. A different account must verify the locked snapshot.

![Draft assessment action Submit and lock for verification](assets/operator-handbook/submit-assessment.webp)

*After checking the charges and receipt groups, choose **Submit and lock for verification** to hand the frozen draft to the verifier.*

## 4. Assessment verifier · Verify the snapshot

- **Queue** — Open **Assessments awaiting verification** on the dashboard, or find the submitted record in **Assessments** and click **Open**.
- **Check** — Compare the locked lines, rule or legal references, receipt groups, and submitted total with the application and supporting evidence.
- **Act** — If they agree, click **Verify snapshot**. If something differs, leave it unverified and refer the exact discrepancy to the preparer or workflow supervisor.
- **Handoff** — **Verified · Awaiting approval** identifies the case for the independent approver.

![Verify assessment panel with Verify snapshot](assets/operator-handbook/verify-assessment.webp)

*Use **Verify snapshot** after checking the locked assessment against the signed application and supporting evidence.*

## 5. Assessment approver · Approve and send the assessment

- **Queue** — Open **Assessments awaiting approval** on the dashboard, or find the verified record in **Assessments** and click **Open**.
- **Check** — Confirm the verified total and the independent preparation and verification. The approver must be a different account from both.
- **Act** — Click **Approve assessment**, then **Prepare payment request** when you have payment preparation permission.
- **Handoff** — **Payment request prepared** confirms the request is ready. The applicant can open the approved assessment from their inbox.

![Approve assessment panel with the separation-of-duties reminder](assets/operator-handbook/approve-assessment.webp)

*The approver reviews the verified snapshot and chooses **Approve assessment**.*

![Payment request panel with Prepare payment request](assets/operator-handbook/prepare-payment.webp)

*After approval, choose **Prepare payment request** if your role has payment permission. The applicant can then open the assessment from the inbox.*

## 6. Applicant · Review and pay

- **Where to go** — Open the applicant **Inbox** and choose **Open assessment**.
- **Check** — Compare the itemized lines and approved total. Review the payment status before attempting payment.
- **Act** — Choose **Generate QR Ph**. After payment, use **Check payment status** to check confirmation. In rehearsal, the simulator supplies the confirmation. Use **View Bagisto order → Invoices** to review the paid invoice.
- **Handoff** — **Payment confirmed by the provider** means Treasury can reconcile the case for collection and receipting. While payment is pending, keep the original reference and avoid a second payment.

## 7. Treasury officer · Record collection and receipts

- **Queue** — Open **Treasury**, find the business, and click **View**.
- **Check** — Compare the provider reference, confirmation, and amount with the approved assessment and paid invoice. Review the receipt group allocations.
- **Act** — Click **Record collection**. Enter the official receipt number and date supplied by the municipality for each displayed group, then click **Record receipt details** for each one.
- **Handoff** — **Receipt coverage complete** means all required groups have a receipt. The applicant can choose **Download official receipt** in the inbox while the permit is pending. The case can go to the permitting officer when other requirements are satisfied.

![Treasury collection panel with Record collection](assets/operator-handbook/record-collection.webp)

*Once the provider confirmation, approved amount and invoice agree, choose **Record collection**.*

![General receipt group with receipt number, date, and Record receipt details](assets/operator-handbook/record-receipt.webp)

*Enter the authorized receipt number and date, then choose **Record receipt details**. Repeat for each required group.*

## 8. Permitting officer · Authorize, issue, and release

- **Queue** — Open **Issuance & release**, find the business, and click **View**.
- **Check** — Confirm the official receipt references, required clearances and any payment or release hold. Check the municipality, permit number, issue and validity dates, signatory, and permit text.
- **Act** — Enter the authorization reference and confirm the requirements, then click **Record authorization**. Complete and confirm the permit details and click **Issue permit PDF**. Open the issued PDF and review the data and receipt references. After the authorized handover, record the recipient, confirm handover, and click **Record release**.
- **Handoff** — The applicant inbox offers **Open business permit**. Verify the released PDF shows the correct permit and receipt numbers. Its QR opens public permit verification.

![Permit authorization reference, requirements confirmation, and Record authorization button](assets/operator-handbook/authorize-permit.webp)

*Confirm the applicable clearances, enter the authorization reference, and choose **Record authorization**.*

![Permit issuance form with validity dates, confirmation and Issue permit PDF](assets/operator-handbook/issue-permit.webp)

*Check the permit number, signatory, dates and text before choosing **Issue permit PDF**.*

![Permit release panel with recipient, handover confirmation, and Record release](assets/operator-handbook/release-permit.webp)

*After handing over the signed permit, record the recipient and choose **Record release**.*

## When a case cannot move

| What you see | What to do |
| --- | --- |
| Missing or incorrect applicant information | The reviewer records a specific note and requests changes before completing review. |
| Office work pending | Leave the assessment pending. Ask the assigned office or workflow supervisor to check the task and its assignment. |
| Assessment or source reference differs | Stop at verification or approval and refer the discrepancy to the responsible officer with the case reference. |
| Payment pending or amount differs | Keep the original payment reference and check provider status. Open **Treasury → Treasury exceptions** for flagged mismatches and resolve the provider evidence before recording collection. |
| Paid invoice missing | Open the Treasury case and use **Recover Bagisto invoice** if that action is available. Recheck the invoice against the assessment before collection. |
| Receipt group incomplete | Record the remaining authorized receipt in Treasury. Confirm receipt coverage before release. |
| Authorization, issuance, or release unavailable | Review the hold or missing action shown on the case, check your permission, and hand off to the responsible role. |

## Rehearse this handbook

Use a disposable store with a published staff-reviewed workflow and the ₱300.00 baseline fee. Keep the live pilot and live QR Ph off. Sign in as each role in turn and work through the ordinary queues above. Verify one paid invoice, the General receipt, the released permit, and its public verification QR. Keep rehearsal screenshots and logs local.
