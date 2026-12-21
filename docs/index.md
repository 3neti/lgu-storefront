# LGU Storefront

## An easy-to-deploy BPLS with Treasury reconciliation

Bring your **Business Permits and Licensing System (BPLS)** online with one dedicated instance for your LGU. Applicants can submit and sign applications, pay through QR Ph, and download official receipts and permits from their accounts. Treasury can follow the same application from the approved assessment through payment, invoicing, receipting, and permit release.

**[See the split-receipt demo](companion-325.md)** · **[Explore deployment and setup](getting-started.md)**

## How LGU Storefront works

Bagisto gives applicants a familiar storefront and account. The LGU controls assessment, review, receipting, and release. The approved charges become the Bagisto order. The applicant pays the approved total by QR Ph, Treasury records collection and official receipts, and the permitting office releases the permit with a QR for public verification.

```mermaid
flowchart LR
    A[Apply online] --> B[Municipal assessment]
    B --> C[Bagisto order and QR Ph]
    C --> D[Treasury collection and receipts]
    D --> E[Permit release and verification]
```

[See the system architecture](architecture.md) · [Deploy and commission an instance](getting-started.md)

## Start with a demo. Commission for your LGU.

Use the Composer installer to bring up a local SQLite demo with simulated QR Ph. For a hosted instance, the deployment guide covers Laravel Cloud with MySQL or PostgreSQL. **Guided Commissioning** takes your team through the catalogue, classifications, fees, document requirements, offices, staff permissions, workflows, and permit templates. Operators can preview imports and see which published versions will apply before putting new settings into use.

![Guided Commissioning Setup order with seven steps, from service catalogue to workflow settings](assets/commissioning/setup-order.webp)

*After deployment, open **Guided Commissioning** in Bagisto Admin. The **Setup order** links to each task, from importing the service catalogue and lines of business to configuring staff, questions, fees, permit templates, and workflows. **Review needed** marks steps that still need attention.*

[See Guided Commissioning](operating.md)

### Import your permit catalogue and lines of business

![Bagisto catalogue import result showing 60 records created in the rehearsal](assets/home/catalogue-import.webp)

*Open **Catalogue imports** from Guided Commissioning to load the LGU’s catalogue into Bagisto. Review the result after import. This rehearsal created 60 catalogue records.*

![Lines of Business workbook preview showing classification codes, names, status, and proposed changes](assets/commissioning/import-preview.webp)

*In **Lines of Business**, preview the workbook to see which classifications are proposed for creation or update and what their status will be. Check the rows before selecting **Apply reviewed import**. Active classifications are available for applicants to choose.*

[See the catalogue and classification import steps](operating.md#prepare-the-inputs-in-order)

### Import and publish application questions

![Imported Application questions workbook marked Draft, with the Fresh Fish Retailer questions and Publish question revision control](assets/home/question-workbook-draft.webp)

*In **Application questions**, preview the workbook and select **Import as draft**. Review the questions each classification will ask, including which answers are required. Confirm the review, then select **Publish question revision**.*

![Application questions screen confirming publication and prompting staff to select the revision for the storefront](assets/home/question-revision-published.webp)

*Publication makes the revision available for selection. Choose **Use on storefront** to apply the reviewed questions to new applications.*

[See the application question setup steps](operating.md#prepare-the-inputs-in-order)

### Set up offices and assign staff

![Starter import preview listing proposed municipal offices and Bagisto role templates, with the existing Engineering office marked Skip](assets/home/starter-offices-roles-preview.webp)

*Start with **Import starter offices and roles**. The preview shows which offices and Bagisto role templates will be created and which existing records will be skipped. Confirm the import after review, then assign roles and memberships to staff separately.*

![Permit Offices in Bagisto Admin showing the BPLO and Engineering office records and a Staff assignments link](assets/home/permit-offices.webp)

*In **Permit Offices**, the commissioning operator sets up the offices that will receive permit work. After checking the office names and active status, open **Staff assignments**.*

![Staff assignments showing the concerned-office Bagisto role and an assigned Engineering membership on a sample account](assets/home/staff-assignments.webp)

*In **Staff assignments**, choose and save a Bagisto role to grant the account’s permissions. Assign office membership separately to identify which office’s work the account may handle. This rehearsal shows an officer with the concerned-office role and Engineering membership.*

[See the offices and staff setup steps](admin-navigation.md#commissioning-and-maintenance)

### Configure and preview your fee schedule

![Bagisto Admin Fee rules editor with the configured LGU and approved fee source](assets/admin-navigation/fee-rules.webp)

*In the **Fee rules editor**, staff enter the LGU’s approved fee source, set default charges, and review which rules apply to each classification before publishing a revision.*

![Admin assessment estimate showing seven fee lines and an estimated total of ₱3,975.00](assets/home/itemized-fee-estimate.webp)

*The itemized preview shows each charge, how it was calculated, the responsible office, and the estimated total. This seven-line BPLS sample totals **₱3,975.00**. LGUs commission their own rates and rules.*

[See the fee setup steps](operating.md#prepare-the-inputs-in-order)

### Customize the permit your LGU issues

![Permit templates editor showing the blank permit artwork, signature thumbnail, and sample permit data](assets/home/permit-templates-editor.webp)

*In **Permit templates**, staff can replace the blank artwork and signature image, adjust field placement, and merge sample permit data to check the layout before publication.*

![Merged Ipil permit specimen with sample business details, signatory, receipt reference, and verification QR placement](assets/home/merged-permit-preview.webp)

*The merged PDF shows how the data sits on the artwork. This Ipil specimen uses sample details and a sample signature. Staff can review the placement, then publish and select their LGU’s reviewed template for issuance.*

[See the permit template setup steps](operating.md#prepare-the-inputs-in-order)

## Run permitting the way your LGU works

- **New and renewed business permits.** Take signed applications and supporting documents online. Carry forward details from eligible prior permits for renewal.
- **Workflows that fit your offices.** Choose an authorized self-service path for eligible classifications, independent staff review, or routing to offices such as Engineering. Configure the steps and responsibilities for each service.
- **One account from application to release.** Applicants can check their status, see when action is required, and download each document as it becomes available. A QR on the released permit opens public verification.
- **Project permits.** Commission Building, Excavation, and Demolition Permits with their own checklists, fees, and templates.

![Bagisto Admin showing the Workflow YAML editor beside the live flowchart, with the approved review path leading to draft assessment](assets/workflow-yaml/live-flowchart.webp)

*In **Workflow definitions**, LGU staff can edit who handles each step and where each outcome sends the application. The live flowchart previews those changes before staff review, publish, and select the version for new applications.*

### Check readiness before publishing

![Guided Commissioning readiness checks showing that a single-officer draft cannot meet independent assessment requirements](assets/commissioning/readiness-issues.webp)

*Guided Commissioning shows what needs attention before staffing settings can be published. In this rehearsal, the selected staff workflow requires independent assessment decisions, so the operator changes the draft to multiple-officer staffing.*

![Guided Commissioning pre-publish preview comparing Published and After publishing and listing selected revisions and template](assets/commissioning/staffing-draft.webp)

*Compare **Published** with **After publishing** to see which workflow and staffing mode would apply to new applications. Also check the selected question revision, fee revision, and permit template before publishing the staffing settings.*

![Guided Commissioning showing the published Multiple officers workflow, selected question and fee revisions, and selected permit template](assets/commissioning/staffing-published.webp)

*After publication, **Published** shows the staffing mode and workflow version that apply to new applications. **Selected revisions and template** shows the question revision, fee revision, and permit template currently in use.*

[See the readiness and publication steps](operating.md#review-and-publish)

[Compare the workflow profiles](workflow-yaml.md) · [See the staff handoffs](operator-handbook.md)

### Rehearse with the Walkthrough Companion

![The Walkthrough script dropdown shown with each option selected, Standard staff-reviewed walkthrough and Split-receipt walkthrough](assets/home/walkthrough-script-dropdown.webp)

In **Guided Commissioning**, choose a walkthrough and select **Launch Walkthrough Companion**. Both were verified on ACME using **Play** from blank commissioning through permit release, followed by **Start over**.

| | [Standard staff-reviewed walkthrough](companion-300.md) | [Split-receipt walkthrough](companion-325.md) |
| --- | --- | --- |
| Sample total | ₱300.00 | ₱325.00 |
| Template review | **Play** continues through template review. | Playback pauses at **Review the template before publishing**. Inspect the permit specimen, then select **Play** again. |
| Official receipts | One General receipt for ₱300.00. | Separate Engineering (₱50.00) and Treasury (₱275.00) receipts. The permit shows both OR numbers. |
| Run again | **Start over → Confirm start over** reopens blank commissioning with the standard script in the same tab. | **Start over → Confirm start over** reopens blank commissioning with the split-receipt script in the same tab. |

![Walkthrough Companion viewer controls in two states. Both show Next and Start over. The idle state shows Play, and the playing state shows Pause.](assets/home/walkthrough-companion-controls.webp)

*Select **Play** to run either demo automatically from catalogue import. Use **Pause** to explain a screen, then **Play** to resume. Both walkthroughs use simulated QR Ph.*

![Movable Walkthrough Companion at step 1 with Step tutorial and the scrollable All tasks list expanded](assets/home/walkthrough-expanded-tutorial.webp)

*Expand **Step tutorial** for instructions for the current task. Open **All tasks** to see the rehearsal sequence and scroll the list to see what comes next. The panel shows the current step number and who acts.*

![Split-receipt Companion paused at template review with Continue review, Play, and Start over visible](assets/companion-325/template-review-pause.webp)

*The split-receipt walkthrough pauses at **Review the template before publishing**. Inspect the permit specimen, then select **Play** again to continue through simulated payment, both receipts, and permit release.*

![Completed Walkthrough Companion at the final step with Finish and Start over buttons](assets/companion-325/rehearsal-finished.webp)

*Playback stops at the completion screen after permit release. Choose **Start over** to rehearse again, or **Finish** to close the disposable store.*

![Walkthrough Companion showing the Start over prompt with Confirm start over and Cancel](assets/home/walkthrough-start-over-confirmation.webp)

*Choose **Start over** to see what will be reset. Select **Confirm start over** to discard the current disposable rehearsal store, or **Cancel** to keep working in it.*

![Guided Commissioning open again at step one of a fresh rehearsal with the live pilot inactive](assets/home/walkthrough-fresh-store.webp)

*After **Confirm start over**, the same script opens at blank Guided Commissioning in the same viewer tab. Select **Play** when you’re ready to run it again. The rehearsal uses a separate disposable store, and the live pilot and live QR Ph stay off.*

[See the Companion walkthrough instructions](getting-started.md#5-run-the-end-to-end-walkthrough)

## What applicants see

[Follow the applicant journey from application or renewal through payment and downloads](applicant-journey.md).

![Municipal storefront with New Business, Building, Excavation, and Demolition Permit options](assets/home/citizen-storefront.webp)

*Applicants start on the storefront and choose a permit service that is accepting online applications. The storefront reflects the services the LGU has made available.*

![New Business Permit activity picker with Micro industry selected as the line of business](assets/home/choose-line-of-business.webp)

*Under **New Business Permit**, the applicant chooses their line of business from the LGU’s published list. In this rehearsal, the selected activity is Micro industry.*

![Application questions showing the required employee count filled in and the Continue application button](assets/home/permit-questions.webp)

*The selected activity determines which questions appear. Here the applicant enters the required employee count, then selects **Continue application**. The answers carry forward to the application for review and signing.*

![Applicant sign-in page with the option to create an account](assets/home/applicant-sign-in.webp)

*After answering the permit questions, the applicant signs in or creates an account. The selected activity and answers carry into a new draft in **My Applications**. In this rehearsal, the answer of **4 employees** appears again on the paper application below.*

![Paper-style Application for Business Permit showing the applicant’s details, line of business, and saved answers](assets/home/paper-application.webp)

*Before signing, the applicant reviews their business details, selected line of business, and saved answers on a form laid out like a paper application.*

![Supporting documents section with sample business registration and proof-of-premises PDFs selected](assets/home/supporting-documents.webp)

*The application lists the documents required for the selected service. In this rehearsal, the applicant selects two PDFs, one for business registration and one for proof of premises, before signing.*

![Applicant declaration and signature pad with a sample drawn signature and the Sign and submit button](assets/home/signature-pad.webp)

*The applicant confirms the declaration and signs directly on the screen with a mouse, trackpad, or touchscreen. **Sign and submit** sends the application for review.*

![My Applications showing a released renewal, a submitted Demolition Permit, View links, and unread Permit inbox updates](assets/home/my-applications.webp)

*After submitting, applicants return to **My Applications** to see the status of each request. Choose **View** to check what the application is waiting for or what to do next, and open **Permit inbox** for new updates.*

![Applicant assessment itemizing the ₱275.00 Mayor’s Permit fee and ₱50.00 Engineering review fee](assets/home/applicant-assessment.webp)

*The applicant can review each approved charge before paying. In the split-receipt rehearsal, the Mayor’s Permit fee and Engineering review fee add up to ₱325.00.*

![Simulated QR Ph payment for ₱325.00 with a Check payment status button](assets/home/applicant-qr-ph.webp)

*The payment screen shows the approved total, the QR Ph code, and **Check payment status**. This screenshot is from the simulator.*

![Applicant Permit inbox with buttons to open the released business permit and download the official receipt](assets/home/applicant-inbox.webp)

*The signed-in applicant receives updates as the application progresses. In this rehearsal, the inbox offers the official receipt and the released permit as separate actions.*

## How staff review and approve an application

![BPLO review actions in Bagisto Admin with a review note and the Request changes and Complete review buttons](assets/operator-handbook/complete-review.webp)

*The Business Permits and Licensing Office (BPLO) reviews the signed application and supporting documents. Staff can request a correction with a note the applicant can see, or complete review to move the case forward.*

![Permit Office Inbox with an open Building Permit task assigned to Engineering](assets/home/assigned-office-inbox.webp)

*When the published workflow calls for Engineering review, the assigned officer opens the case from the **Office inbox**. This Building Permit rehearsal shows a task waiting for an Engineering outcome.*

![Engineering review panel with submitted PDF links, a replacement request, and Record office outcome](assets/home/engineering-review.webp)

*Engineering can open the submitted site plan and proof of authority, request a replacement, or record the review outcome. In this Building Permit flow, assessment waits until the required Engineering review is complete.*

![Assessment preparation panel with charge, amount, and source fields and the Submit and lock for verification button](assets/operator-handbook/submit-assessment.webp)

*The preparer checks each charge, its source, and its receipt group. **Submit and lock for verification** freezes those amounts for an independent check.*

![Independent verification panel with the Verify snapshot button](assets/operator-handbook/verify-assessment.webp)

*A different officer checks the locked charges and their sources against the signed application and supporting evidence. **Verify snapshot** sends the verified assessment to the approver.*

![Independent assessment approval panel showing the approver requirements and Approve assessment button](assets/operator-handbook/approve-assessment.webp)

*In the staff-reviewed workflow, one officer prepares the assessment, another verifies it, and a third approves the verified amounts. The approved total is then used for the applicant’s payment request.*

[See the staff review and approval steps](operator-handbook.md#2-bplo-reviewer-review-the-submission)

## Treasury reconciliation and reports

| Available in Bagisto Admin | What staff can see and do |
| --- | --- |
| **Cross-service reconciliation** | Trace an application across its pinned fee revision, approved assessment, QR Ph status, Bagisto invoice, official receipt groups, and permit release. See where a case is still waiting. |
| **Treasury exceptions** | Find amount mismatches, missing invoices, and incomplete receipt groups. Open the case, review its evidence, and resolve the issue before it advances. |

![Cross-service reconciliation showing a released Business Permit Renewal and a Demolition Permit awaiting payment](assets/home/cross-service-reconciliation.webp)

*Cross-service reconciliation brings the assessment, payment, invoice, receipts, and release into one row per application. In this rehearsal, the renewal is released and the Demolition Permit is still waiting for payment.*

![Treasury exceptions showing ₱925.00 requested, ₱924.99 reported, and release pending payment](assets/home/treasury-exceptions.webp)

*Treasury exceptions flags the one-centavo shortfall on the same Demolition Permit. Staff can open the Treasury record to review the payment evidence while release remains on hold.*

[Find the Treasury reports in Admin](admin-navigation.md#daily-permit-operations)

### How Treasury records collection and receipts

![Treasury collection panel with the Record collection button](assets/operator-handbook/record-collection.webp)

*The Treasury officer checks the provider confirmation against the approved assessment and paid invoice, then selects **Record collection**.*

![General receipt group showing the receipt number, date, and Record receipt details button](assets/operator-handbook/record-receipt.webp)

*The officer enters the municipality’s official receipt number and date, then selects **Record receipt details**. This rehearsal shows one General receipt group. When payment is allocated across several groups, Treasury records an official receipt for each one.*

## See one payment produce two official receipts

The **split-receipt walkthrough** follows a staff-reviewed application through assessment, a simulated ₱325.00 QR Ph payment, and a matching paid Bagisto invoice. Treasury records a ₱275.00 receipt for the Mayor’s Permit fee and a ₱50.00 receipt for the Engineering fee. The released permit shows both official receipt numbers and a public verification QR. The amounts are sample charges for the demo.

![The paid Bagisto invoice in the split-receipt demo, with separate Mayor’s Permit and Engineering fee lines](assets/companion-325/paid-invoice.webp)

*One assessment and one payment. The invoice shows both charges, and each receipt group gets its own official receipt.*

![Engineering official receipt for ₱50.00 with receipt number TEST-OR-ENGINEERING](assets/companion-325/engineering-receipt.webp)

*The Engineering receipt records the ₱50.00 share of the same payment under **TEST-OR-ENGINEERING**.*

![Treasury official receipt for ₱275.00 with receipt number TEST-OR-TREASURY](assets/companion-325/treasury-receipt.webp)

*The Treasury receipt records the ₱275.00 Mayor’s Permit fee under **TEST-OR-TREASURY**. The two receipts add up to the ₱325.00 paid invoice.*

### How the permitting office authorizes, issues, and releases

These Bagisto Admin screens show the staff actions that follow receipting. The split-receipt permit below shows the resulting document.

![Permit authorization panel showing the authorization reference, clearance confirmation, and Record authorization button](assets/operator-handbook/authorize-permit.webp)

*After checking the recorded receipts, applicable clearances, and any holds, the officer enters the authorization reference and selects **Record authorization**.*

![Permit issuance form showing issue and validity dates and the Issue permit PDF button](assets/operator-handbook/issue-permit.webp)

*The issuing officer checks the permit details, signatory, and validity dates, then selects **Issue permit PDF**.*

![Permit release panel showing the recipient, handover confirmation, and Record release button](assets/operator-handbook/release-permit.webp)

*After handing over the signed permit, the officer records the recipient, confirms the handover, and selects **Record release**. The applicant can then open the released permit from the inbox.*

![Released business permit footer showing both official receipt numbers and the public verification QR](assets/companion-325/permit-or-and-qr.webp)

*The released permit shows **TEST-OR-ENGINEERING** and **TEST-OR-TREASURY**. Scanning the permit QR opens its public verification page.*

![Public Business permit record confirming the rehearsal permit was issued and released, with its permit number and recorded validity dates](assets/home/public-permit-verification.webp)

*Scanning the permit QR opens this public record without signing in. It shows whether the permit was recorded as issued and released, along with the permit number, issue date, and recorded validity dates.*

**[Follow the split-receipt demo from setup to release](companion-325.md)** · [Run the demo with the ACME presenter guide](acme-presenter.md)

[Admin navigation](admin-navigation.md) · [Architecture](architecture.md) · [Documentation development](documentation-development.md)
