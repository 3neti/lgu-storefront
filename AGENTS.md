# LGU project context

This project starts from Bagisto 2.5.2. Its first module is LGU business permitting and Treasury integration for digital services and documents. Extend Bagisto through supported boundaries and keep municipal assessment, collection, official receipt, authorization and permit release as distinct responsibilities.

## Development and LGU commissioning

- This is a product for licensing to different LGUs. During development, choose representative classifications, prices, costs, fees, calculations, workflow roles, templates and receipt numbers as needed. Use synthetic or reference-derived fixtures and simulated QR Ph to exercise the full workflow. Treat authority and sign-off records in rehearsals as test data. Proceed with development configuration, publication and testing without waiting for an external LGU, Treasury or permitting office approval.
- Keep rates, accounting and receipt rules, settlement details, staffing and issuance settings configurable. Each deploying LGU supplies its own configuration during commissioning and confirms the applicable authority and operating procedures before live use. Keep the live pilot inactive during development rehearsals.
- Enforce the same application safeguards in rehearsals. Check required inputs and fee rules, preserve revision pins and approved amounts, enforce the configured staff permissions, and reconcile payment, invoices and receipts. Development approval can satisfy a simulated workflow step using the appropriate test actors.

Read `resources/reference/bagisto-research.md` and the source PDFs under `resources/reference/`. The previous BPLS experiment is at `/Users/rli/PhpstormProjects/bpls-bagisto`: consult its `docs/agents/BAGISTO_BPLS_COMPASS.md`, `docs/productization/BAGISTO_BPLS_IMPLEMENTATION_PLAN.md`, and `compatibility/README.md` for evidence and limitations. It is not a production-ready implementation or an instruction to copy its code.

Confirm installed package versions and consult relevant documentation and existing conventions before changes. Never run `bagisto:install` against a database containing data: it wipes the database. Preserve immutable approved financial amounts and verify authorization and payment reconciliation in any design.
