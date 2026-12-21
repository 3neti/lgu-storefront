# Guided Commissioning

In Bagisto Admin, open **Permit Workflow → Open commissioning guide**. Use **Setup order** to commission the instance and **Preview before publishing workflow settings** to see which inputs new applications will use. Install the instance first using [Getting Started](getting-started.md).

## Prepare the inputs in order

![Setup order in a blank rehearsal store with steps marked Review needed](assets/commissioning/setup-order.webp)

*Start at **Setup order**. Each row links to its maintenance screen and shows whether its input is configured or still needs review.*

| Step | What to do | What to check |
| --- | --- | --- |
| Service catalogue | Open **Catalogue imports** and import the service workbook or CSV. | New Business Permit is available as a storefront entry. |
| Lines of business | Open **Lines of Business**, preview the classification workbook, then apply it. | Active classifications are available for applicants to select. |
| Offices and roles | Preview and apply **Starter offices and roles**, then assign Bagisto roles and office memberships to staff. | Staff can open the assigned queues. For staff assessment, preparation, verification, and approval go to distinct accounts. |
| Application questions | Import the workbook in **Application questions**, review and publish it, then select the revision. | Required inputs are present for each relevant classification. |
| Fee rules | Preview the calculation in the **Fee rules editor**. Review coverage, publish the revision, then select it for new applications. | Check each charge, its inputs, and the total. A missing rule or required determination needs attention before using that classification. |
| Permit template | In **Permit templates**, upload artwork, check the field map and signature slot, and preview a merge. Publish and select the reviewed version. | The preview fits the artwork and shows the expected data. |
| Workflow settings | Validate and publish the YAML in **Workflow definitions**. Choose the staffing mode and any classification overrides, then save for review. | The preview shows the intended workflow version and mode for the default and each override. |

```mermaid
flowchart TD
    A[Import service catalogue] --> B[Import lines of business]
    B --> C[Import offices and roles and assign staff]
    C --> D[Publish and select application questions]
    D --> E[Preview, publish and select fee rules]
    E --> F[Preview, publish and select permit template]
    F --> G[Publish workflow YAML and save staffing draft]
    G --> H{Review selected inputs and readiness}
    H -->|Issue found| I[Correct the affected input]
    I --> H
    H -->|Ready| J[Publish workflow settings]
    J --> K[Verify a new application uses the intended versions]
```

See [Workflow YAML](workflow-yaml.md) for the three working profiles and instructions for creating, validating, and updating a definition.

### Preview a workbook before applying it

![Import error identifies the invalid status on a workbook row](assets/commissioning/import-error.webp)

*If a workbook fails validation, use the row and field in the error to fix the source file, then run **Preview workbook** again.*

![Lines of Business import preview comparing current and workbook names, status, and proposed action](assets/commissioning/import-preview.webp)

*The corrected **Lines of Business** preview shows what will change by code. Check the proposed names, statuses, and actions before choosing **Apply reviewed import**.*

## Review and publish

1. Compare **Published** with **After publishing** for the default and each classification override.
2. Verify the selected question revision, fee revision, and permit template. Resolve any **Workflow readiness issues**, then publish the staffing settings.
3. Submit a new rehearsal application and verify its selected workflow and fee evidence. Existing applications retain their pinned revisions.

![Workflow readiness issues shows a single-officer staffing mode that cannot be published](assets/commissioning/readiness-issues.webp)

*Open **Workflow readiness issues** to see what must change. In this rehearsal the single-officer draft is blocked, so the operator returns to staffing settings and chooses the supported multiple-officer mode.*

![Commissioning preview compares the published selection with the proposed staffing draft and lists selected inputs](assets/commissioning/staffing-draft.webp)

*Before publishing, compare **Published** with **After publishing**. Also check the selected question revision, fee revision, and template. Their selections are managed on their own screens.*

![Commissioning preview shows the staffing settings after publication](assets/commissioning/staffing-published.webp)

*After publication, the guide shows the active staffing settings in **Published**. The **After publishing** column disappears when there is no draft to compare.*

A draft is editable. A published revision can be selected. Selection controls which revision new applications use. Pilot activation has its own readiness check and approval process. See the [pilot runbook](https://github.com/3neti/lgu-storefront/blob/main/INSTANT-CHECKOUT-PILOT.md) for live rollout.

### Recognize draft, published, and selected

The rehearsal uses the same Riverglen permit template in all three states. Check its status and available actions before moving on.

![Permit template row marked Draft with preview and publication controls](assets/commissioning/template-draft.webp)

*Draft. Open the specimen PDF, review it, and confirm the review before publishing.*

![Permit template row marked Published with the Use for issuance button](assets/commissioning/template-published.webp)

*Published. The version is available. Choose **Use for issuance** when this is the version the municipality wants to use.*

![Permit template row marked Selected](assets/commissioning/template-selected.webp)

*Selected. New staff-issued permits use this template. Guided Commissioning lists it under **Selected revisions and template**.*

## Commission additional services

Guided Commissioning also shows readiness for business permit renewal and configuration for Building, Excavation, and Demolition Permits. Review renewal fee coverage against the prior-permit register. For each project permit, confirm the storefront label and visibility, workflow, fee, document checklist, and published template before publishing its configuration.

## Rehearse the handoff

For day-to-day queues, evidence checks, and staff handoffs after commissioning, use the [Operator Handbook](operator-handbook.md).

Use the [ACME presenter guide](acme-presenter.md) and its step-by-step scripts to rehearse commissioning through payment and release in a disposable store with simulated QR Ph.
