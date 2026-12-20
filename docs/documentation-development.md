# Documentation development

## Preview and build

Run from the storefront repository with Python 3.12.

```sh
python3.12 -m venv .venv-docs
.venv-docs/bin/python -m pip install -r requirements-docs.txt
.venv-docs/bin/mkdocs serve
.venv-docs/bin/mkdocs build --strict
```

Read the Docs uses the same `mkdocs.yml` and requirements through `.readthedocs.yaml`. Import the GitHub repository into Read the Docs and trigger a build from the branch containing those files.

## Develop the shared plugin locally

The standard build uses the shared docs-tooling plugin with automatic root Markdown discovery disabled. The navigation is defined explicitly in `mkdocs.yml`. The Getting Started, Architecture, and ACME presenter pages include their canonical root guides. The two step-by-step pages are generated from the Companion YAML fixtures on each build, so changes to step order, actors, and guidance belong in those scripts. Both guides add selected ACME demo screenshots indexed by step ID in the MkDocs hook. Publication copies live in `docs/assets/companion-300/` and `docs/assets/companion-325/`. Keep full captures and run logs in local evidence storage.

If you have the 3neti docs-tooling checkout at `../packages/docs-tooling`, you can try local plugin changes in a separate virtual environment.

```sh
python3.12 -m venv .venv-docs-local
.venv-docs-local/bin/python -m pip install -e ../packages/docs-tooling
.venv-docs-local/bin/3neti-docs serve
.venv-docs-local/bin/3neti-docs build --strict
```
