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

## Use the shared tooling locally

If you have the 3neti docs-tooling checkout at `../packages/docs-tooling`, install it into the same virtual environment.

```sh
.venv-docs/bin/python -m pip install -e ../packages/docs-tooling
.venv-docs/bin/3neti-docs serve --config-file mkdocs.tooling.yml
.venv-docs/bin/3neti-docs build --config-file mkdocs.tooling.yml --strict
```

The local configuration uses the shared plugin for Markdown extensions, Mermaid, and repository-relative links. It disables automatic discovery of root Markdown so both builds use the selected pages in `docs/`. Keep shared-tooling-dependent features out of published pages until they work in the Read the Docs build too.

Once docs-tooling has a published, immutable release that Read the Docs can install, pin that release in `requirements-docs.txt` and use the shared plugin in the hosted configuration.
