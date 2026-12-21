# Bagisto Admin navigation

Sign in at `/admin` on your LGU's instance. Open a municipal item in the Bagisto sidebar, then use the **Permit workspace** tabs to move between queues and setup pages. The sidebar and workspace use different labels for some screens. Both labels are shown below.

Role names describe typical assignments. The permissions on the signed-in Bagisto role govern which pages and actions appear. Municipal office membership, delegated authority, application status, and independent assessment checks also govern who can act on a specific record.

![Municipal entries in the Bagisto Admin sidebar](assets/admin-navigation/sidebar.webp)

*The municipal sidebar starts at Business permits. Open Permit Workflow for configuration or Permit Offices for office and staff maintenance.*

## Commissioning and maintenance

| Where to go in Admin | Who can access it | What to do there |
| --- | --- | --- |
| **Permit Workflow → Open commissioning guide** (or **Commissioning guide** in the workspace) | Commissioning operator with `permit-commissioning` | Follow setup in order, resolve readiness gaps, and preview the selected revisions. Use the service sections to configure Building, Excavation, and Demolition, and the renewal section to check coverage. [Guided Commissioning](operating.md) |
| **Commissioning guide → Catalogue imports** or **Settings → Data Transfer → Imports** | Catalogue operator with the applicable Bagisto import permissions | Import the service catalogue. Use **Catalog → Products** with catalogue permissions to inspect the products and SKUs. [Catalogue setup](operating.md#prepare-the-inputs-in-order) |
| **Permit Workflow → Setup & maintenance → Lines of Business** | Commissioning operator with `permit-commissioning` | Create, edit, retire, or preview and import classifications. [Classification setup](operating.md#prepare-the-inputs-in-order) |
| **Permit Workflow → Setup & maintenance → Application questions** | Commissioning operator with `permit-commissioning` | Preview a question workbook, then review, publish, and select its revision. [Application questions setup](operating.md#prepare-the-inputs-in-order) |
| **Permit Workflow → Setup & maintenance → Fee rules editor** or **Advanced rule entry** | Commissioning operator with `permit-commissioning` | Preview itemized fees and coverage, review rules, and publish and select the applicable revision. For renewals, use **Commissioning guide → Renewal readiness → Edit renewal fee rules**. [Fee setup](operating.md#prepare-the-inputs-in-order) · [Renewal readiness](operating.md#commission-additional-services) |
| **Commissioning guide → Renewal readiness → Import prior permits** | Commissioning operator with `permit-commissioning` | Preview and import a prior-permit CSV, then review pending matches and approve the verified customer match. [Renewal readiness](operating.md#commission-additional-services) |
| **Permit Workflow → Setup & maintenance → Permit templates** | Commissioning operator with `permit-commissioning` | Manage artwork, field placement and signature, preview a merged PDF, then publish and select the template. [Template setup](operating.md#prepare-the-inputs-in-order) |
| **Permit Workflow → Workflow definitions** (also a workspace tab) | Commissioning operator with `permit-commissioning` | Edit and validate YAML, inspect the flowchart, and publish a version. [Create or update a workflow](workflow-yaml.md#create-or-update-a-workflow) |
| **Permit Workflow → Staffing settings**, **Review draft**, or **Pilot activation** | Commissioning operator with `permit-commissioning`, subject to the readiness checks for the action | Select staffing mode and overrides, review and publish settings, or check pilot readiness. [Review and publish](operating.md#review-and-publish) |
| **Permit Workflow → Setup & maintenance → Import starter offices and roles** | Commissioning operator with `permit-commissioning`. Import can grant only permissions the operator holds. | Preview and import the starter offices and Bagisto roles. Assign staff separately. [Offices and roles setup](operating.md#prepare-the-inputs-in-order) |
| **Permit Offices → Staff assignments** (or **Offices & staff** in the workspace) | Staff administrator with `permit-maintenance`, subject to role-grant permissions | Maintain offices and delegations, assign existing Bagisto roles, and manage office memberships. Use **Settings → Users** and **Settings → Roles** with the applicable Bagisto permissions to maintain accounts and role definitions. [Offices and roles setup](operating.md#prepare-the-inputs-in-order) |
| **Commissioning guide → Walkthrough Scripts** or **Launch Walkthrough Companion** | Demo Admin with all permissions, where the rehearsal viewer is enabled and both live switches are off | Validate and preview a walkthrough script or launch a disposable rehearsal. [Standard staff-reviewed walkthrough](companion-300.md) · [Split-receipt walkthrough](companion-325.md) |

### Commissioning screens

![Commissioning guide panel listing seven setup steps and their readiness](assets/admin-navigation/setup-order.webp)

*Setup order links to each commissioning screen. Configured and Review needed show which inputs are ready and which still need attention.*

![Fee rules editor with the Permit workspace tabs and LGU-wide fee fields](assets/admin-navigation/fee-rules.webp)

*The Fee rules editor starts with the approved fee source and LGU-wide rules. Use Jump to fee preview to check the estimate.*

## Daily permit operations

| Where to go in Admin | Who can access it | What to do there |
| --- | --- | --- |
| **Business permits** (workspace **Applications**) | BPLO reviewer or router with `business-permits` | Open the signed application, review documents, request corrections, and route required office work. [Review the submission](operator-handbook.md#2-bplo-reviewer-review-the-submission) |
| **Business permits → Office inbox** | Concerned-office officer, such as Engineering or MENRO, with `business-permits` and an eligible assignment or approved delegation for the work | Act on assigned reviews, office charges or no-charge decisions, and required certifications. [Office-coordination profile](workflow-yaml.md#working-profile-3-office-coordination) |
| **Permit assessments** (workspace **Assessments**) | Preparer with `permit-assessments` | Prepare and lock the draft. [Submit a draft](operator-handbook.md#3-assessment-preparer-submit-a-draft) |
| **Permit assessments → Open** | Verifier with `permit-assessments` for queue access and `permit-assessments.verify` for the action | Verify the locked snapshot using a different account from the preparer. [Verify the snapshot](operator-handbook.md#4-assessment-verifier-verify-the-snapshot) |
| **Permit assessments → Open** | Approver with `permit-assessments` for queue access and `permit-assessments.approve` for the action | Approve the verified snapshot using a third account. **Prepare payment request** requires `permit-payments`. [Approve and send the assessment](operator-handbook.md#5-assessment-approver-approve-and-send-the-assessment) |
| **Sales → Orders** or **Sales → Invoices** | Staff with the relevant Bagisto Sales permissions | Find the native Bagisto order or invoice and compare its lines and total with the approved assessment. [Split-receipt walkthrough](companion-325.md) |
| **Permit treasury → View** (workspace **Treasury**) | Treasury officer with `permit-treasury` | Confirm payment evidence, record collection and each receipt group, and handle applicable corrections. [Record collection and receipts](operator-handbook.md#7-treasury-officer-record-collection-and-receipts) |
| **Permit treasury → Cross-service reconciliation** or **Treasury exceptions** | Treasury officer with `permit-treasury` | Compare assessment, payment, invoice, receipt, and release. Work flagged mismatches, missing invoices, and incomplete receipt groups. [When a case cannot move](operator-handbook.md#when-a-case-cannot-move) |
| **Permit release → View** (workspace **Issuance & release**) | Permitting officer with `permit-release` for the queue and the appropriate action permission (`permit-release.authorize`, `permit-release.issue`, or `permit-release.release`) | Check holds and prerequisites, record authorization, issue the PDF, or record handover. [Authorize, issue, and release](operator-handbook.md#8-permitting-officer-authorize-issue-and-release) |

If a menu is missing, check the assigned Bagisto role in **Offices & staff → Staff assignments** with your staff administrator. If the queue is visible and an action is missing, check the action permission, the case status, the office assignment, and any hold displayed on the record.

### Staff queue screens

The screenshots show an Admin view. Your account may show fewer workspace tabs based on its assigned permissions.

![Applications tab selected on the Business permit review queue](assets/admin-navigation/applications.webp)

*Open Applications to review submissions and request corrections. This demo queue has no applications waiting for review.*

![Office inbox tab selected on the Permit office inbox](assets/admin-navigation/office-inbox.webp)

*Use Office inbox for assigned office reviews and certifications. The queue shows how many tasks are open.*

![Assessments tab with the Business, Selected classification, Assessment, and Action columns](assets/admin-navigation/assessments.webp)

*In Assessments, use the Assessment status to find work ready for preparation, verification, or approval.*

![Treasury tab with Cross-service reconciliation and Treasury exceptions buttons](assets/admin-navigation/treasury.webp)

*Permit treasury links to Cross-service reconciliation and Treasury exceptions above the queue.*

![Issuance and release tab with Official receipt, Status, and Action columns](assets/admin-navigation/release.webp)

*Issuance & release lists applications with recorded receipts. Use the case status to check where authorization, issuance, or handover stands.*
