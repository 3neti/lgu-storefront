# Getting started with an LGU instance

**Operator cheat sheet.** Start with the verified Composer release below. The Laravel Cloud controller is planned. See the [deployment implementation plan](DEPLOYMENT-PLAN.md) for acceptance checks.

Install one instance per LGU from an exact Composer release. Give each instance its own HTTPS domain, database, application key, private storage, backups, staff accounts, and settlement credentials. LGU-specific settings are commissioned on that instance.

The default is a local rehearsal on the DevOps workstation. Stand up a fresh store, commission representative inputs, and walk the principals through a complete permit journey with simulated QR Ph. Use Laravel Cloud when you explicitly choose a hosted deployment.

## 1. Prepare the instance inputs

| Input | What to prepare |
|---|---|
| Release | The published GitHub tag. This guide uses `v0.1.1`. |
| Instance manifest | An absolute path in `INSTANCE` to the LGU's instance YAML. For the current local bootstrap, include the instance key, URL, and expected database name. Supply commissioning files separately in Admin. Resolve relative file paths from the manifest directory. |
| Runtime secrets | An absolute path in `SECRETS` to a restricted environment file outside the installation directory. Supply the database credentials and other secrets required for the selected target. |
| Commissioning files | Bagisto catalogue, Lines of Business and question workbooks, workflow and fee YAML, and permit artwork. Include prior permits, receipt stock, and other inputs where applicable. |
| Local workstation | PHP, Composer, private storage, and a local web server such as Herd. Use a private SQLite file with `pdo_sqlite` or an empty local MySQL database. The Composer dependency list still requires `pdo_mysql`. Serve Laravel from `public/`. Run a worker and scheduler when the walkthrough exercises queued imports or automatic reconciliation. |

## 2. Install and commission locally (default)

From the parent directory where you want the instance, install Composer version `0.1.1` into a fresh `acme` directory. Use the same package and version with a different directory name for another LGU. The release was verified on PHP 8.4.22. [GitHub release](https://github.com/3neti/lgu-storefront/releases/tag/v0.1.1)

```sh
composer create-project --no-interaction --prefer-dist \
  --repository='{"type":"vcs","url":"https://github.com/3neti/lgu-storefront.git"}' \
  3neti/lgu-storefront acme 0.1.1
cd acme
```

Prepare a complete local environment file based on `.env.example`. Set `APP_ENV=local`, `APP_CURRENCY=PHP`, the local URL, and the empty MySQL database credentials. Supply the first Admin email and a unique password of at least 12 characters through the process environment. The password is required for initial seeding only.

```sh
npm ci
npm run build:workflow-editor
composer lgu:bootstrap -- --manifest="$INSTANCE" --env-file="$SECRETS" --no-interaction
```

The local manifest names the expected database and URL explicitly.

```yaml
key: riverglen-local
url: http://riverglen.test
database: riverglen_local
```

The bootstrap writes a fresh local `.env` or uses matching existing configuration. It preserves the application key, migrates without wiping tables, seeds Bagisto's base data without sample products, and prints the storefront and Admin URLs. Foundation setup ends at **Ready for Admin review**. Use Guided Commissioning for the LGU files.

For an interrupted first install, rerun the bootstrap with the same instance manifest and key. It rejects a populated database that it did not initialize. For a repeatable reset, use the disposable Chromium profile below, which creates a fresh database and removes it after the run.

```sh
PERMIT_RECORDING_FRESH_BOOTSTRAP=1 PERMIT_RECORDING_PROFILE=blank-store \
  bash tests/e2e-pw/record-permit-scenario.sh
```

Add `PERMIT_RECORDING_BOOTSTRAP_RECOVERY=1` to rehearse ACME recovery and upgrade. The run interrupts bootstrap after the database claim, resumes with the same manifest, and commissions and issues a permit using simulated QR Ph. It then applies a test-only forward migration and compares the Admin account, application key, selected revisions, and issued permit before and after. The audit and recordings stay in the local rehearsal output.

### Use SQLite for a fresh local demo

In a checkout with SQLite bootstrap support, use SQLite 3.44 or newer and set `DB_CONNECTION=sqlite` in the local environment file. Set `DB_DATABASE` to an absolute `.sqlite` path in an existing private directory, outside `public/`, and use that exact path as `database` in the manifest. Leave `DB_URL` unset. Bootstrap creates the file if needed and keeps the original instance identity on reruns. Use the same build and bootstrap commands above. [SQLite 3.44 release notes](https://sqlite.org/releaselog/3_44_0.html)

For the disposable Chromium run, use:

```sh
PERMIT_RECORDING_DB_DRIVER=sqlite PERMIT_RECORDING_FRESH_BOOTSTRAP=1 \
  PERMIT_RECORDING_PROFILE=blank-store bash tests/e2e-pw/record-permit-scenario.sh
```

The runner removes the SQLite database after the walkthrough. Use MySQL for the cloud instance and for release checks that exercise production database concurrency.

### Walk the principals through the local instance

Open the local Admin and storefront URLs printed by the bootstrap. Show Guided Commissioning and the published inputs, then apply as a citizen and follow the assessment, simulated payment, receipt, and permit release. Show the inbox, both PDF downloads, and public QR verification from the local browser. Keep the live pilot inactive and keep any recordings and captures local.

### Upgrade an existing local instance from `v0.1.0`

Back up the existing database, `.env`, and instance storage. Pause the local web server and queue worker for the dependency swap. Install `v0.1.1` into a separate directory using the command above, then set `RELEASE_DIR` to its absolute path and open the existing `v0.1.0` instance directory. This release changes only the two Composer files, so use those files from the fresh release. Keep the installed `.env`, app key, database, storage, and original manifest. Do not rerun Composer's project creation or generate a new key in the existing instance.

```sh
cp "$RELEASE_DIR/composer.json" "$RELEASE_DIR/composer.lock" .
composer install --no-interaction --prefer-dist
composer lgu:bootstrap -- --manifest="$INSTANCE" --no-interaction
```

The verified upgrade used the existing configured `.env` and reported `Nothing to migrate`. Restart the local server and worker, verify Admin access and the selected revisions, and open an existing permit's public verification URL. The upgrade rehearsal preserved the pinned assessment, invoice, receipt, and issued PDF. Keep the live pilot inactive.

### Audit the release dependencies

Run both commands from the instance directory after installing or upgrading. The first checks the entire lockfile, including development packages. The second scopes the check to production dependencies. Both returned zero advisories when the published `v0.1.1` package was verified.

```sh
composer audit --locked
composer audit --locked --no-dev
```

## 3. Deploy and commission on Laravel Cloud (optional)

For the planned Cloud path, from a prepared controller checkout with its dependencies installed, supply the same LGU inputs plus writable paths for the compiled configuration, deployment state, and evidence. The controller deploys the exact release and invokes the same bootstrap on the target.

```sh
bin/lgu-deploy continuous \
  --instance="$INSTANCE" \
  --secrets="$SECRETS" \
  --compiled="$COMPILED" \
  --state="$STATE" \
  --evidence="$EVIDENCE" \
  --adapter=laravel-cloud \
  --apply \
  --commission
```

On retry, use the same instance and state path. Retain the state file with the operator's deployment records. Keep secrets and environment files outside the evidence.

## 4. Finish in Bagisto Admin

Open the Admin URL printed by the command. **Ready for Admin review** means the report identifies the items to finish in **Permit Workflow → Commissioning guide**. **Commissioned** means the selected services passed the technical and commissioning checks. Live QR Ph activation is a separate operation.

1. Preview imports and verify the catalogue, classifications, and published intake questions.
2. Import starter offices and roles, then explicitly assign staff and Engineering membership.
3. Review, publish, and select workflows, fee revisions, and permit templates for each enabled service. Verify receipt groups, numbering or stock, and issuance settings.
4. Run a development acceptance case with simulated QR Ph and verify that the assessment, invoice, receipt, and released permit reconcile.

For deployment-specific authority and readiness, see the [pilot runbook](INSTANT-CHECKOUT-PILOT.md) and [sign-off packet](INSTANT-CHECKOUT-PILOT-SIGN-OFF.md).
