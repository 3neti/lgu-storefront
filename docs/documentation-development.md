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

The standard build uses the shared docs-tooling plugin with automatic root Markdown discovery disabled. The navigation is defined explicitly in `mkdocs.yml`, and the published guides live in `docs/`.

If you have the 3neti docs-tooling checkout at `../packages/docs-tooling`, you can try local plugin changes in a separate virtual environment.

```sh
python3.12 -m venv .venv-docs-local
.venv-docs-local/bin/python -m pip install -e ../packages/docs-tooling
.venv-docs-local/bin/3neti-docs serve
.venv-docs-local/bin/3neti-docs build --strict
```
