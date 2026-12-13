# Instant permit checkout pilot sign-off

**Municipality:** ____________________\
**Target deployment URL:** ____________________\
**Classification and exact catalogue SKU:** ____________________\
**Approved fixed fee in PHP and fee authority reference:** ____________________\
**Published workflow version and pilot window:** ____________________\
**Pilot coordinator:** ____________________

This packet records two decisions. First, Treasury and the permitting office authorize one supervised live transaction using the approved SKU and fee. After reviewing the transaction evidence, both offices decide whether that SKU can open to the public.

The previous ₱1.00 Herd test verified that the scheduler could reconcile a real QR Ph payment and deliver both PDFs. The supervised transaction below verifies the municipality’s own settlement account, receipt series, and permit authority on the target deployment. See the [pilot runbook](INSTANT-CHECKOUT-PILOT.md).

## Treasury approval for the supervised transaction

- [ ] **Fee.** Approve the exact SKU, fixed fee, and fee authority. Confirm the amount covers all charges required for this automatic path and matches the storefront and checkout amounts.
- [ ] **Collection and settlement.** Approve the payee the applicant should see, the receiving account and its owner, provider fees, and the settlement report Treasury will use. Reference account details in Treasury’s controlled records.
- [ ] **Official receipt.** Approve the issued PDF as the official receipt for this workflow, including its layout, required fields, receipt series, and initial stock. Confirm that the numbers are reserved for this checkout. If the approved process requires staff to complete a printed receipt, hold automatic receipt delivery.
- [ ] **Exceptions.** Name the person responsible for reconciliation, receipt stock, and paid transactions awaiting fulfillment. Agree on how to handle late or mismatched payments and failed issuance without asking an applicant to pay again.

**Treasury approver and title:** ____________________\
**Decision:** ☐ Authorize supervised transaction ☐ Hold\
**Conditions, approval reference, and date:** ____________________

## Permitting office approval for the supervised transaction

- [ ] **Eligibility.** Approve the classification and the application types that qualify. Identify cases that must go to staff review, including those with outstanding inspections, clearances, or variable fees.
- [ ] **Issuance authority.** Approve automatic issuance for the eligible cases and record the authority and required conditions. Confirm the staff accounts used for preparation, verification, and approval.
- [ ] **Permit document.** Approve the generated PDF format, signatory and signing method, permit numbering, issue and validity dates, and the information displayed by public QR verification.
- [ ] **Exceptions.** Name the person responsible for resolving permit issuance failures and handling corrections or cancellations under the municipality’s approved process.

**Permitting approver and title:** ____________________\
**Decision:** ☐ Authorize supervised transaction ☐ Hold\
**Conditions, approval reference, and date:** ____________________

## Supervised live transaction record

Keep checkout access restricted to authorized testers during this exercise. Use one approved SKU and one payment at the approved fee.

| Step | Pass condition | Witness |
|---|---|---|
| Check the deployment | The approved workflow version and only the agreed SKU are enabled for instant checkout. The scheduler is running, the authorized receipt stock is loaded, and the public verification URL uses the target HTTPS domain. | Pilot coordinator |
| Submit and pay once | The applicant sees the approved amount and expected QR Ph payee. Neither PDF is available before payment confirmation. | Treasury and pilot applicant |
| Observe automatic reconciliation | The scheduler confirms the exact amount through x-change and completes fulfillment without a manual payment-status check. Refreshing leaves one payment, one collection, one receipt allocation, and one issued and released permit. | Treasury and pilot coordinator |
| Verify settlement and receipt | Treasury matches the payment reference and amount to the actual settlement report, accounts for provider fees, and verifies the downloaded receipt against the approved format and number series. | Treasury |
| Verify the permit and access | The applicant downloads both PDFs. The permitting office verifies the permit details and scans its public verification QR. A second signed-in account receives HTTP 404 for both download URLs. | Permitting office and pilot coordinator |

**Application and payment references:** ____________________\
**Scheduled confirmation time:** ____________________\
**Settlement reference and date:** ____________________\
**Official receipt number and permit number:** ____________________\
**Evidence location:** ____________________\
**Exceptions, owner, and resolution:** ____________________

## Public activation decision

Activate only after Treasury accepts the actual settlement and official receipt, and the permitting office accepts the issued permit and its verification. If settlement is pending or a check fails, keep public activation on hold and resolve the existing transaction. Confirm that unlisted SKUs still follow staff review and that the activation owner can pause new instant checkouts without interrupting fulfillment for paid applications.

| Office | Decision | Approver and date |
|---|---|---|
| Treasury | ☐ Approve public activation ☐ Hold | ____________________ |
| Permitting office | ☐ Approve public activation ☐ Hold | ____________________ |

**Activation owner and approved time:** ____________________
