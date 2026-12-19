# Getting started with an LGU instance

**Operator cheat sheet.** Use a [tagged Composer release](README.md#install-a-tagged-release) or a repository checkout for local bootstrap. The Laravel Cloud controller is planned. See the [deployment implementation plan](DEPLOYMENT-PLAN.md) for acceptance checks.

Install one instance per LGU from an exact Composer release. Give each instance its own HTTPS domain, database, application key, private storage, backups, staff accounts, and settlement credentials. LGU-specific settings are commissioned on that instance.

The default is a local rehearsal on the DevOps workstation. Stand up a fresh store, commission representative inputs, and walk the principals through a complete permit journey with simulated QR Ph. Use Laravel Cloud when you explicitly choose a hosted deployment.

## 1. Prepare the instance inputs

| Input | What to prepare |
|---|---|
| Release | The exact published Composer version in `LGU_VERSION`. |
| Instance manifest | An absolute path in `INSTANCE` to the LGU's instance YAML. For the current local bootstrap, include the instance key, URL, and expected database name. Supply commissioning files separately in Admin. Resolve relative file paths from the manifest directory. |
| Runtime secrets | An absolute path in `SECRETS` to a restricted environment file outside the installation directory. Supply the database credentials and other secrets required for the selected target. |
| Commissioning files | Bagisto catalogue, Lines of Business and question workbooks, workflow and fee YAML, and permit artwork. Include prior permits, receipt stock, and other inputs where applicable. |
| Local workstation | PHP, Composer, an empty local MySQL database, private storage, and a local web server such as Herd. Serve Laravel from `public/`. Run a worker and scheduler when the walkthrough exercises queued imports or automatic reconciliation. |

## 2. Install and commission locally (default)

From the LGU checkout, prepare a complete local environment file based on `.env.example`. Set `APP_ENV=local`, `APP_CURRENCY=PHP`, the local URL, and the empty MySQL database credentials. Supply the first Admin email and a unique password of at least 12 characters through the process environment. The password is required for initial seeding only.

```sh
composer install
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

The published release will replace the initial checkout and dependency preparation with the proposed `composer create-project 3neti/lgu-storefront riverglen "$LGU_VERSION"` entry point.

### Walk the principals through the local instance

Open the local Admin and storefront URLs printed by the bootstrap. Show Guided Commissioning and the published inputs, then apply as a citizen and follow the assessment, simulated payment, receipt, and permit release. Show the inbox, both PDF downloads, and public QR verification from the local browser. Keep the live pilot inactive and keep any recordings and captures local.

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
