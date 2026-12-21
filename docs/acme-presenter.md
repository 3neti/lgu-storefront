--8<-- "ACME-PRESENTER-CHEAT-SHEET.md"

## Follow the script step by step

Open the [Split-receipt walkthrough](companion-325.md) beside the viewer for the demo above. It follows the running Companion, including the separate Engineering and Treasury receipts. The [Standard staff-reviewed walkthrough](companion-300.md) covers the baseline case with one General receipt. Both use sample fees and simulated payment.

```mermaid
sequenceDiagram
    participant Operator as Commissioning operator
    participant Applicant
    participant Review as Review and assessment staff
    participant Treasury
    participant Release as Permit officer
    Operator->>Operator: Commission a disposable store
    Applicant->>Review: Sign and submit the application
    Review->>Applicant: Approve assessment and send payment request
    Applicant->>Treasury: Confirm simulated QR Ph and view paid invoice
    Treasury->>Applicant: Record the Engineering and Treasury receipts
    Release->>Applicant: Release the permit with both OR numbers
    Operator->>Operator: Start over with the same YAML in a blank store
```
