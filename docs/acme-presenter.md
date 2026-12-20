--8<-- "ACME-PRESENTER-CHEAT-SHEET.md"

## Follow the script step by step

Open the [₱325.00 ACME script](companion-325.md) beside the viewer. It follows the same order and actor handoffs as the running Companion. The [₱300.00 baseline](companion-300.md) is also available in Guided Commissioning.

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
