--8<-- "ACME-PRESENTER-CHEAT-SHEET.md"

## Follow the script step by step

Keep the illustrated guide for your selected script open beside the viewer. Both guides use sample fees and simulated payment. [Standard staff-reviewed walkthrough](companion-300.md) · [Split-receipt walkthrough](companion-325.md)

```mermaid
sequenceDiagram
    participant Operator as Commissioning operator
    participant Applicant
    participant Review as Review and assessment staff
    participant Treasury
    participant Release as Permit officer
    Operator->>Operator: Select Play and commission a disposable store
    opt Split-receipt walkthrough
        Operator->>Operator: Review the template and select Play again
    end
    Applicant->>Review: Sign and submit the application
    Review->>Applicant: Approve assessment and send payment request
    Applicant->>Treasury: Confirm simulated QR Ph and view paid invoice
    Treasury->>Applicant: Record the General receipt or the Engineering and Treasury receipts
    Release->>Applicant: Release the permit with the receipt references and verification QR
    Operator->>Operator: Start over with the same YAML in a blank store
```
