# Workflow YAML

Workflow YAML defines the route a permit application follows after submission. It names the steps, the action and assigned role for each step, and where the application goes after each outcome. An LGU can use the same storefront for automatic checkout, independent staff assessment, or work routed to multiple offices.

## How it fits the architecture

| Layer | What it controls |
| --- | --- |
| **Bagisto** | The service catalogue, customer accounts, orders, and invoices. |
| **Published workflow YAML** | The sequence of supported actions, assignments, transitions, and guards for a permit case. |
| **Commissioned settings** | Which workflow applies by default or to a specific classification, who occupies each role or office, which fee revision computes the charges, and which template is selected. |
| **Permit domain** | The actions and safeguards. It validates assessment evidence, reconciles the exact payment through x-change, checks receipt coverage, and enforces authorization and release. |
| **Companion YAML** | The demo’s script, sample inputs, screen guidance, and playback. It exercises the permit workflow in a disposable store. |

The same application can feel like a shopping cart for an eligible fixed-fee service and show a staff review queue for another classification. In instant checkout, the assessment still exists. An authorized system actor handles it, so the applicant can proceed to payment without waiting for an office. See [Architecture](architecture.md) for the application boundaries and [Guided Commissioning](operating.md) for the selected inputs.

## Read a step

This is the review step in the staff-reviewed profile:

```yaml
review:
  action: review_application
  assigned_to: bplo
  transitions:
    approved: draft_assessment
    changes_requested: amend
```

The BPLO reviewer opens **Applications**. **Complete review** produces the `approved` outcome and sends the case to assessment preparation. **Request changes** produces `changes_requested` and returns the case to the applicant. The `amend` step sends it back to `review` on resubmission.

- `workflow` and `version` identify the definition. `start` points to the first named step.
- `action` is a capability registered in the application. `assigned_to` is a supported role, the applicant, the system actor, or an office assignment supported by the action. Actual staff assignments come from commissioning.
- `transitions` map action outcomes to step IDs. A terminal step has an empty transition map.
- `guarded_transitions` declare supported events that also require a named condition enforced in code. For example, sending a project permit back for document correction after QR Ph was issued can require proof that the old payment was safely closed.

## Create or update a workflow

1. **Decide where the applicant waits.** List the steps that require a municipal decision and the ones the system is authorized to perform. Identify who acts, what evidence they need, and what happens if work is returned.
2. **Open Workflow definitions in Bagisto Admin.** Create a draft from the closest starter example. To update a definition, open its published version and use **Create new version**. The editor copies the YAML and proposes a higher version.
3. **Edit and validate.** Use Monaco’s schema suggestions and flowchart. Check the starting step, reachable branches, valid role and action names, return paths, and route to completion. Click **Save and review draft**, then inspect the server validation results and the diagram.
4. **Publish and select.** Use **Publish workflow definition** to make the version available. In **Permit Workflow**, choose the staffing mode, select the definition, and set any classification overrides. Review the result in **Guided Commissioning**, resolve readiness issues, and publish settings for new applications.
5. **Rehearse the selected version.** Use a disposable store and simulated QR Ph. Check the expected actor's queue, the approved amount, which evidence advances the case, and the invoice, receipts, and permit. Also try the branch you changed and confirm the expected hold or return path.

Applications keep the definition ID and hash they were pinned to. A new selection applies to new applications. For a case already in a queue, use its pinned definition and the [Operator Handbook](operator-handbook.md) to trace the handoff.

To get comfortable editing a definition, trace one case from start to finish, then trace a correction loop, then rehearse a different profile. If the change is about price, use the fee rules. If it is about a person’s permission or office membership, use staff maintenance. Change the workflow when the sequence, assignment, or outcome changes. A new municipal action, guard, or approval policy requires implementation and verification before the YAML can use it.

### Follow an example in Monaco

These screenshots use the **Staff review · Ipil rehearsal** starter in a disposable store. The example saves and publishes version 3.

Place the cursor inside a step and press **Ctrl+Space** to open schema suggestions. The list depends on where the cursor is.

![Monaco suggests fields under the review step](assets/workflow-yaml/fields.webp)

*On a blank line under `review`, Monaco suggests fields such as `action`, `assigned_to`, and `transitions`.*

![Monaco suggests review_application as an action value](assets/workflow-yaml/action-values.webp)

*After `action:`, choose a supported action. The review step uses `review_application`.*

![Monaco suggests bplo as an assigned_to value](assets/workflow-yaml/role-values.webp)

*After `assigned_to:`, choose a supported role. The review step uses `bplo`.*

![The Monaco editor and live flowchart show the updated draft_assessment transition](assets/workflow-yaml/live-flowchart.webp)

*The review step’s `approved` outcome now points to `draft_assessment`. Check the renamed step in the live flowchart, then choose **Save and review draft**.*

### Review and publish the draft

![The review page lists each step, action, assignment, and outcome](assets/workflow-yaml/transition-table.webp)

*On the saved draft, read **Steps and transitions** to confirm the action, role, and destination for each outcome. The review step should still send requested changes back to the applicant.*

![The Publication panel shows Validation passed and the publish button](assets/workflow-yaml/publish-review.webp)

*Once the draft passes validation and you’ve checked the paths, click **Publish workflow definition**.*

![The published version provides an Open Permit Workflow link](assets/workflow-yaml/published.webp)

*Use **Open Permit Workflow** to select the published version. Review and publish the staffing settings when you want new applications to use it.*

## Working profile 1 · Instant checkout

**Definition `instant_permit` v2.** Use this for eligible fixed-fee services with an authorized system actor and automatic fulfillment configured. Commission the fixed fee, QR Ph, receipt stock and template, permit template and signatory, and numbering. The applicant supplies the details and pays. The system records the approved assessment, waits for confirmation, and fulfills the documents when all checks pass.

```mermaid
flowchart LR
    A[Applicant chooses service and submits details] --> B[System prepares and approves fixed assessment]
    B --> C[Applicant pays by QR Ph]
    C --> D[System confirms the exact amount]
    D --> E[Record collection and allocate official receipt]
    E --> F[Authorize issue and release permit]
    F --> G[Applicant downloads receipt and permit]
```

```yaml
--8<-- "app/Domain/BusinessPermits/Definitions/instant-permit.v2.yaml"
```

## Working profile 2 · Staff-reviewed

**Definition `staff_permit` v3.** Use this when staff review the application and three distinct accounts prepare, verify, and approve the assessment. Treasury records collection and the official receipt after verified payment. The permitting office authorizes, issues, and releases the permit. The [Operator Handbook](operator-handbook.md) shows the queues, evidence checks, and actions for these handoffs.

```mermaid
flowchart LR
    A[BPLO review] -->|Changes requested| R[Applicant amends]
    R --> A
    A -->|Complete review| B[Prepare assessment]
    B --> C[Independent verification]
    C --> D[Independent approval]
    D --> E[QR Ph confirmation]
    E --> F[Treasury collection and receipt]
    F --> G[Authorize issue and release]
```

```yaml
--8<-- "app/Domain/BusinessPermits/Definitions/staff-permit.v3.yaml"
```

## Working profile 3 · Office coordination

**Definition `office_permit` v2.** Use this when the selected service requires office work, such as review by Engineering or MENRO. BPLO routes the case. Configured offices record their outcomes before independent assessment. After payment and receipting, the workflow waits for the required certifications before permit authorization. The guarded paths support documented correction and reconciliation events where the service implements them.

```mermaid
flowchart LR
    A[BPLO review and routing] --> B[Routed offices record outcomes]
    B --> C[Prepare verify and approve assessment]
    C --> D[QR Ph confirmation]
    D --> E[Treasury collection and receipt]
    E --> F[Required office certifications]
    F --> G[Authorize issue and release]
```

```yaml
--8<-- "app/Domain/BusinessPermits/Definitions/office-permit.v2.yaml"
```

## Single officer · Pending implementation

**Single officer** appears in the staffing choices. Readiness currently blocks this mode because the staff assessment workflow requires three distinct accounts. A single-officer profile needs an implemented policy for which decisions one officer may make and how the application records that authority. Use the self-service profile for an eligible service that needs zero staff intervention, or the staff-reviewed profile when independent assessment decisions are required.
