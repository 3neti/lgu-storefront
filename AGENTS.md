# LGU project context

This project starts from Bagisto 2.5.2. Its intended first module is LGU business permitting and treasury integration; offerings are digital services or documents, not physical goods. Extend Bagisto through supported boundaries and keep municipal assessment, collection, official receipt, authorization and permit release as distinct responsibilities. Validate legal rules and current LGU practice before implementing rates or workflows.

Read `resources/reference/bagisto-research.md` and the source PDFs under `resources/reference/`. The previous BPLS experiment is at `/Users/rli/PhpstormProjects/bpls-bagisto`: consult its `docs/agents/BAGISTO_BPLS_COMPASS.md`, `docs/productization/BAGISTO_BPLS_IMPLEMENTATION_PLAN.md`, and `compatibility/README.md` for evidence and limitations. It is not a production-ready implementation or an instruction to copy its code.

Confirm installed package versions and consult relevant documentation and existing conventions before changes. Never run `bagisto:install` against a database containing data: it wipes the database. Preserve immutable approved financial amounts and verify authorization and payment reconciliation in any design.
