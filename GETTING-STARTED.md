# Getting started with an LGU instance

**DevOps cheat sheet.** Use the [LGU Storefront GitHub repository](https://github.com/3neti/lgu-storefront) for release tags, deployment examples, and the application source. Install a tagged release locally first. Laravel Cloud is the preferred hosted path, and teams with an established CI/CD pipeline can use their own hosting. See the [deployment implementation plan](https://github.com/3neti/lgu-storefront/blob/main/DEPLOYMENT-PLAN.md) for acceptance checks.

Install one instance per LGU from an exact Composer release. Give each instance its own HTTPS domain, database, application key, private storage, backups, staff accounts, and settlement credentials. LGU-specific settings are commissioned on that instance.

Start with SQLite for a local demo with simulated QR Ph. Use the target cloud database engine for local checks that exercise concurrent payment reconciliation and receipt allocation. Choose a dedicated MySQL or PostgreSQL database per LGU for cloud deployment.

## Choose your next step

| I want to… | Start here |
|---|---|
| Install a local demo from GitHub | [One-command local install](#2-install-and-commission-locally-default) |
| Open the storefront and Admin | [Run locally with Herd or Artisan](#open-the-local-storefront-and-admin) |
| Deploy a staging or LGU instance | [Laravel Cloud deployment](#3-deploy-and-commission-on-laravel-cloud-optional) or [another CI/CD pipeline](#deploy-through-another-cicd-pipeline) |
| Load the LGU’s settings and files | [Commission in Bagisto Admin](#4-finish-in-bagisto-admin) |
| Present a complete permit case | [Launch and control the Companion](#5-run-the-end-to-end-walkthrough) |
| Resume, upgrade, or audit an instance | [Resume bootstrap](#bootstrap-or-resume-from-an-existing-checkout) or [verification, recovery, and upgrades](#local-verification-recovery-and-upgrades) |

## 1. Prepare the instance inputs

The one-command SQLite install creates the local bootstrap inputs for you. Prepare a separate manifest and credentials file for a manual or hosted install.

| Input | What to prepare |
|---|---|
| Release | The exact [published GitHub tag](https://github.com/3neti/lgu-storefront/releases). The local example uses `v0.1.5`; the recorded Cloud PostgreSQL example used `v0.1.4`. |
| Instance manifest | An absolute path in `INSTANCE` to the LGU's instance YAML. Include the instance key, URL, and the SQLite path or server database name. Supply commissioning files separately in Admin. Resolve relative file paths from the manifest directory. |
| Runtime secrets | An absolute path in `SECRETS` to a restricted environment file outside the installation directory. Supply the database credentials and other secrets required for the selected target. |
| Commissioning files | Bagisto catalogue, Lines of Business and question workbooks, workflow and fee YAML, and permit artwork. Include prior permits, receipt stock, and other inputs where applicable. |
| Local workstation | PHP 8.4 or newer, Composer, Node.js and npm, private storage, and either Herd or Laravel’s local server. Use a private SQLite file with `pdo_sqlite`, an empty local MySQL database, or an empty local PostgreSQL database with `pdo_pgsql`. The Composer dependency list still requires `pdo_mysql`. Serve Laravel from `public/`. Run a worker and scheduler when the walkthrough exercises queued imports or automatic reconciliation. |

## 2. Install and commission locally (default)

From the parent directory, use Composer to fetch the project directly from GitHub. Install the published `v0.1.5` release into a fresh `acme` directory and bootstrap a local SQLite store in one command. The release was verified with the command below using the documented password environment variable and Composer's `--no-interaction` flag. [GitHub release](https://github.com/3neti/lgu-storefront/releases/tag/v0.1.5)

```sh
LGU_LOCAL_SETUP=1 composer create-project --prefer-dist --repository='{"type":"vcs","url":"https://github.com/3neti/lgu-storefront.git"}' 3neti/lgu-storefront acme 0.1.5
```

The directory name supplies the default URL, `http://acme.test`. Set `LGU_LOCAL_SETUP_URL` to override it. The hook installs the locked frontend dependencies, builds the workflow editor, and runs the SQLite bootstrap. On first setup, enter a password of at least 12 characters for `admin@acme.test`. For unattended setup, supply `LGU_BOOTSTRAP_ADMIN_PASSWORD` in the process environment and optionally set `LGU_BOOTSTRAP_ADMIN_EMAIL`.

When setup reports **Ready for Admin review. Live pilot inactive.**, open the storefront or Bagisto Admin at `/admin/login`. Live QR Ph stays disabled.

### Open the local storefront and Admin

Pick the local URL before the first bootstrap. Use that URL for both the storefront and Admin.

**Herd.** The default install uses `http://acme.test`. If the project is outside a parked directory, link it from the project directory. [Herd site management](https://herd.laravel.com/docs/macos/sites/managing-sites)

```sh
cd acme
herd link acme
```

Open `http://acme.test` for the storefront and `http://acme.test/admin/login` for Bagisto Admin.

**Artisan local server.** If you prefer to run without Herd, use the following as the first install in a fresh `acme` directory. The URL override matches the port the server will listen on.

```sh
LGU_LOCAL_SETUP=1 LGU_LOCAL_SETUP_URL=http://localhost:8000 LGU_BOOTSTRAP_ADMIN_EMAIL=admin@acme.test composer create-project --prefer-dist --repository='{"type":"vcs","url":"https://github.com/3neti/lgu-storefront.git"}' 3neti/lgu-storefront acme 0.1.5
```

```sh
cd acme
php artisan serve --host=127.0.0.1 --port=8000
```

Open `http://localhost:8000` for the storefront and `http://localhost:8000/admin/login` for Admin. Keep the terminal running while testing. [Laravel local development](https://laravel.com/php/docs/13.x/installation)

Sign in with the Admin account created during bootstrap and follow [Finish in Bagisto Admin](#4-finish-in-bagisto-admin) to commission the local instance. To see a ready-to-run example with disposable data, use [the Companion](#5-run-the-end-to-end-walkthrough).

### Bootstrap or resume from an existing checkout

Use this path if you want to evaluate the current code in the GitHub repository. The `v0.1.5` package is the verified one-command install example. The newer browser Companion and split-receipt script are available in the current checkout and deployed ACME demo.

To prepare a separate local checkout, clone [the repository](https://github.com/3neti/lgu-storefront), run `composer install --no-interaction`, then bootstrap the fresh checkout. To resume a Composer-installed instance where setup was skipped or interrupted, run the same setup command from that instance’s directory using its original URL.

```sh
composer lgu:setup-local -- --url=http://acme.test
```

For the Artisan server, use `--url=http://localhost:8000` if that is the URL you chose for this instance. For a fresh checkout at that URL, supply `LGU_BOOTSTRAP_ADMIN_EMAIL=admin@acme.test` when you run setup. A rerun preserves the database, app key, and Admin account. Releases through `v0.1.4` use the manual setup below.

### Configure SQLite manually or from an earlier release

Prepare the file at `SECRETS` based on `.env.example`. Use `pdo_sqlite` with SQLite 3.44 or newer. Set `APP_ENV=local`, `APP_CURRENCY=PHP`, the local URL, `DB_CONNECTION=sqlite`, and `DB_DATABASE` to an absolute `.sqlite` file path in an existing private directory outside `public/`. Leave `DB_URL` unset. Supply the first Admin email and a unique password of at least 12 characters through `LGU_BOOTSTRAP_ADMIN_EMAIL` and `LGU_BOOTSTRAP_ADMIN_PASSWORD`. These credentials are required for initial seeding. [SQLite 3.44 release notes](https://sqlite.org/releaselog/3_44_0.html)

Use the same URL and database path in the manifest. Replace the example path with one on your machine.

```yaml
key: acme-local
url: http://acme.test
database: /path/to/private/acme.sqlite
```

```sh
npm ci
npm run build:workflow-editor
composer lgu:bootstrap -- --manifest="$INSTANCE" --env-file="$SECRETS" --no-interaction
```

Bootstrap creates the SQLite file if needed and writes the local `.env` or uses matching existing configuration. It preserves the application key, migrates without wiping tables, seeds Bagisto's base data without sample products, and prints the storefront and Admin URLs. Foundation setup ends at **Ready for Admin review**. Use Guided Commissioning for the LGU files.

For an interrupted first install, rerun bootstrap with the same manifest and application key. It rejects a populated database that it did not initialize.

## 3. Deploy and commission on Laravel Cloud (optional)

Use Laravel Cloud when you want the documented provisioning and resume flow. The deployment controller runs from your workstation and deploys a known GitHub release. The example below provisions staging first. [Laravel Cloud deployments](https://laravel.com/cloud/docs/deployments)

1. **Check out the controller.** From a workspace outside the installed demo, clone the GitHub repository, fetch its release tags, and install the controller dependencies. An existing checkout can start with the tag fetch.

   ```sh
   git clone https://github.com/3neti/lgu-storefront.git
   cd lgu-storefront
   git fetch --tags
   composer install --no-interaction
   ```

2. **Prepare the manifest.** Copy the MySQL or PostgreSQL example. Set the release tag, GitHub source branch, instance key, environment and database name. Confirm that the source branch tip matches the tag before applying.
3. **Preview the deployment.** Run the [dry run](#preview-a-fresh-cloud-deployment) and check the application, database engine, Admin URL, and pinned release.
4. **Apply and bootstrap.** Sign in to the intended Cloud organization and run the [apply command](#apply-and-resume-a-cloud-deployment). Keep the state file for retries and the bootstrap credentials private.
5. **Check staging.** Open the generated URL and `/admin/login`. Confirm the release and database, the health check at `/up`, and that the live pilot and live QR Ph are off. Then [commission the LGU in Admin](#4-finish-in-bagisto-admin) and [rehearse through permit release](#5-run-the-end-to-end-walkthrough).

Provision a dedicated database for each cloud LGU. Choose the engine that the deployment team can operate and restore, and use the same engine for staging checks.

| Cloud database | When to choose it | Connection |
|---|---|---|
| MySQL | Continue with MySQL for an existing LGU instance or a team with established MySQL hosting, backups, and monitoring. | Set `DB_CONNECTION=mysql` and supply the instance connection settings. |
| PostgreSQL | Choose PostgreSQL for a new instance when managed Postgres fits the deployment or the team already operates PostgreSQL. | Set `DB_CONNECTION=pgsql` and the provider's TLS settings (`DB_SSLMODE`). Use a direct connection for bootstrap. |

Start new LGU instances with a fresh database and commission them with the LGU's imports, selected revisions, and templates. Transfers between engines are a separate migration. [Laravel Cloud database options](https://laravel.com/cloud/deploy-a-laravel-app)

### Preview a fresh cloud deployment

Run the controller from a Git checkout with Composer dependencies and the release tag available. The `v0.1.4` rehearsal ran from the fresh Composer-installed ACME directory after fetching the tag there. If you are using a fresh Composer install without Git metadata, prepare it as follows. Local bootstrap does not need this step.

```sh
git init -b main
git remote add origin https://github.com/3neti/lgu-storefront.git
git fetch --depth=1 origin refs/tags/v0.1.4:refs/tags/v0.1.4
git reset --mixed 'v0.1.4^{}'
```

Copy the [PostgreSQL example](https://github.com/3neti/lgu-storefront/blob/main/ops/deployment/examples/cloud-postgresql.yaml) or the [MySQL example](https://github.com/3neti/lgu-storefront/blob/main/ops/deployment/examples/cloud-mysql.yaml) to your instance manifest. Set `release` to the published tag you intend to deploy, and choose the instance key, database name, region, environment, and source branch. Supply paths to new local JSON files for the compiled plan and evidence.

```sh
bin/lgu-deploy continuous \
  --instance="$INSTANCE" \
  --compiled="$COMPILED" \
  --evidence="$EVIDENCE" \
  --adapter=laravel-cloud \
  --dry-run
```

The preview uses `x-deploy` to inspect the tagged release's Composer lockfile and records its commit and SHA-256 digest. It shows the proposed application, database cluster type, deployment commands, and Admin URL. It needs no Cloud credentials and makes no Cloud requests. Keep the plan, evidence, and reviewer ZIP local. Local installation still uses `composer lgu:bootstrap`.

### Apply and resume a cloud deployment

Authenticate the Laravel Cloud CLI to the intended organization. Set `LARAVEL_CLOUD_TOKEN` in the process environment if the CLI has credentials for several organizations. Use a fresh application name and set `cloud.branch` to a GitHub branch whose tip matches the published tag. The example branch is `main`, which may have moved beyond the selected release. Apply checks both refs before provisioning and checks the active Cloud deployment and its runtime Composer lockfile before bootstrap. [Laravel Cloud CLI](https://github.com/laravel/cloud-cli)

Choose a private local state file and keep it for retries. To include remote bootstrap, put `LGU_BOOTSTRAP_ADMIN_EMAIL` and `LGU_BOOTSTRAP_ADMIN_PASSWORD` in a separate env file with permissions `0600`. The controller passes the password through Cloud's secret store and keeps it out of deployment state, evidence, and command arguments. Use `--cloud-url` to commission on the generated Cloud HTTPS URL. An explicit manifest URL must match the Cloud environment URL when that option is omitted.

```sh
bin/lgu-deploy continuous \
  --adapter=laravel-cloud --apply --commission --cloud-url \
  --instance="$INSTANCE" --state="$STATE" --secrets="$SECRETS" \
  --evidence="$EVIDENCE"
```

Apply provisions the application, environment, and dedicated database, then builds and deploys the pinned release with PHP 8.4 and Node 22. It disables push-to-deploy and keeps the Cloud-managed URL private during installation. A static asset serves as a temporary startup probe because Bagisto redirects `/up` to the installer on an empty database. `--commission` verifies the release, runs bootstrap, restores `/up` health probes, enables the URL, and returns the Admin URL for Guided Commissioning. For PostgreSQL, use the provider's direct database connection for bootstrap. The live pilot stays inactive and the payment provider stays disabled in the new environment.

### Configure MySQL deployment and resume

From a controller checkout that includes configurable Cloud MySQL deployment, set the options in the [MySQL example](https://github.com/3neti/lgu-storefront/blob/main/ops/deployment/examples/cloud-mysql.yaml), then run the apply command above. The controller provisions the selected private MySQL 8.4 cluster through the Cloud API and attaches a dedicated database. The deployed release remains the exact tag in your manifest.

| Manifest option | Default | What it controls |
|---|---|---|
| `cloud.app_name` | `lgu-<instance key>` | The Cloud application name. The cluster name is derived from the instance key. |
| `cloud.mysql_cluster_size` | `mysql-flex-512mb` | The provider's MySQL size identifier. Choose a size available in the target organization and region. |
| `cloud.bootstrap_timeout_seconds` | `600` | Time allowed for the remote migration and seed process, from 60 to 900 seconds. Use the same state file when increasing it for a retry. |

After interrupting the local controller, rerun the same apply command with the same manifest and state. Recorded Cloud resources and an in-flight bootstrap command are reused. Use a fresh evidence filename if the previous command already wrote its evidence. Review the provider status if resource creation failed before the controller could record its identity.

The disposable MySQL rehearsal used release `v0.1.5`, an explicit app name, `mysql-flex-512mb`, and a 650-second bootstrap timeout. Interruptions after cluster creation, during deployment, and during bootstrap reused the saved resources, deployment, and remote command. The running commit and Composer lockfile matched the tag, the Admin sign-in page returned HTTP 200, and the live pilot and live QR Ph were off.

### Resume and verify remote PostgreSQL bootstrap

Use the same manifest, state, and credentials with a fresh local `RESUME_EVIDENCE` filename. The controller reuses recorded resource and deployment IDs. If Cloud returned an ambiguous result and the resource cannot be matched, it stops for operator inspection.

```sh
bin/lgu-deploy continuous \
  --adapter=laravel-cloud --apply --commission --cloud-url \
  --instance="$INSTANCE" --state="$STATE" --secrets="$SECRETS" \
  --evidence="$RESUME_EVIDENCE"
```

The published `v0.1.4` PostgreSQL rehearsal verified these results:

- The active Cloud deployment matched release commit `79afd57`, and the remote Composer lockfile SHA-256 matched the tag.
- Remote bootstrap reported **Ready for Admin review. Live pilot inactive.** The rerun reused the same app, environment, database, and deployment IDs and reported **Nothing to migrate**.
- Once bootstrap opened the Cloud URL, `/up` and `/admin/login` both returned HTTP 200.

For a disposable rehearsal, retire the test Cloud resources and temporary exact-release branch when finished. Keep the verification evidence and reviewer ZIP local and leave the live pilot inactive.

### Host the walkthrough on Laravel Cloud

Use an HTTPS environment with one App replica, Node and the project’s npm dependencies, Chromium, and the Poppler `pdftotext` and `pdftoppm` tools. Enable the Puppeteer build add-on to install Chromium, or set `PERMIT_WALKTHROUGH_CHROMIUM` to the executable provided by the host. Confirm the runner has enough memory alongside Bagisto before opening the demo to users. Keep both live switches off and set `PERMIT_WALKTHROUGH_HOSTED=true` on the demo environment.

Launch from Guided Commissioning as a full-permission Admin. The runner inherits a small environment and uses a separate SQLite database, app key, and writable directories for each rehearsal. **Start over** replaces that rehearsal’s data and storage. **Finish** closes the session and removes the temporary server files. Capture reviewer evidence on your desktop.

### ACME Laravel Cloud MySQL demo

The `acme-storefront` staging application in `us-east-1` was initially bootstrapped from `v0.1.5`. It uses a dedicated private MySQL 8.4 cluster and the `acme_storefront` database. The original deployment branch, `codex/acme-storefront-v0.1.5`, was pinned to the release commit. Remote bootstrap verified the commit and Composer lockfile before exposing the HTTPS storefront. [ACME storefront](https://acme-storefront-staging-lzhb9w.laravel.cloud) · [Bagisto Admin](https://acme-storefront-staging-lzhb9w.laravel.cloud/admin/login)

For a separate demo, use the MySQL manifest and apply commands above with a fresh app, private database, and local state file. The original ACME deployment used a deployment-local name override and a separate Cloud API call for cluster creation. The current controller supports both settings in the manifest.

In Guided Commissioning, import the service catalogue, classification register, and question workbook. ACME has 60 active classifications, published question revision #1, the selected ₱300.00 Micro Industry fee revision #1, and the published `staff_permit` v3 definition selected in **Multiple officers** mode. The BPLO reviewer has a BPLO membership. Separate Treasury accounts prepare, verify, and approve the assessment. The verifier and approver have assessment queue access and distinct decision permissions. Keep Admin and staff credentials in private storage.

Desktop Chromium verified ACME application #1 from signing through permit release. The approved assessment, confirmed simulated QR Ph payment, Bagisto order, Treasury collection, and single paid invoice all reconciled at **₱300.00**. The applicant downloaded receipt `DEMO-ACME-OR-0001` while the permit was pending. The released permit `DEMO-ACME-PERMIT-0001` carried that receipt number, and its QR opened public verification after the standard build was restored.

The temporary simulator required a private rehearsal key and could only process the approved ₱300.00 assessment for application #1. The deployed demo now uses the standard build. The live pilot and live QR Ph stayed off throughout. Keep screenshots, PDFs, and audit output local.

### Deploy through another CI/CD pipeline

Use the same pinned GitHub tag and one instance per LGU. The hosting team supplies its own release, environment, worker, scheduler, and rollback automation. Use the [deployment implementation plan](https://github.com/3neti/lgu-storefront/blob/main/DEPLOYMENT-PLAN.md) for the project’s acceptance checks.

1. In CI, check out the selected tag, install Composer dependencies from the lockfile, and build the workflow editor with `npm ci` and `npm run build:workflow-editor`.
2. Provision the target’s HTTPS domain, dedicated database, private storage, backups, and secrets. Point the web server at `public/`. Preserve the application key, private storage, and database across releases.
3. For the first install, run `composer lgu:bootstrap` with the instance manifest and private environment file using [the bootstrap command above](#configure-sqlite-manually-or-from-an-earlier-release). Set the manifest and environment for the hosted database and URL. For an upgrade, back up the existing instance and run forward migrations against that same database. Configure the worker and scheduler for queued imports and reconciliation as applicable.
4. Verify the running release, health check, and Admin sign-in on staging. Leave both live switches off, then complete the same Admin commissioning and simulated walkthrough below.

## 4. Finish in Bagisto Admin

Open the Admin URL printed by the command. **Ready for Admin review** means the report identifies the items to finish in **Permit Workflow → Commissioning guide**. **Commissioned** means the selected services passed the technical and commissioning checks. Live QR Ph activation is a separate operation.

1. Preview imports and verify the catalogue, classifications, and published intake questions.
2. Import starter offices and roles, then explicitly assign staff and Engineering membership.
3. Review, publish, and select workflows, fee revisions, and permit templates for each enabled service. Verify receipt groups, numbering or stock, and issuance settings.
4. Run a development acceptance case with simulated QR Ph and verify that the assessment, invoice, receipt, and released permit reconcile.

Follow [Guided Commissioning](https://lgu-storefront.readthedocs.io/en/latest/operating/) for the import sequence, readiness checks, and the difference between draft, published, and selected. Use the [Bagisto Admin navigation guide](https://lgu-storefront.readthedocs.io/en/latest/admin-navigation/) to locate each screen and its required permission. Apply the same checklist to the local instance and the hosted instance. Load the commissioning files for the target LGU into that instance’s own database.

For deployment-specific authority and readiness, see the [pilot runbook](https://github.com/3neti/lgu-storefront/blob/main/INSTANT-CHECKOUT-PILOT.md) and [sign-off packet](https://github.com/3neti/lgu-storefront/blob/main/INSTANT-CHECKOUT-PILOT-SIGN-OFF.md).

## 5. Run the end-to-end walkthrough

Use the Walkthrough Companion to demonstrate a working instance to the LGU team. The full walkthrough opens a disposable store with sample inputs and simulated QR Ph. Keep the live pilot and live QR Ph off throughout the rehearsal.

On a current local checkout, run `npx playwright install chromium` if the Playwright browser is missing. The local walkthrough also uses Poppler’s `pdftotext` and `pdftoppm`, and ZBar’s `zbarimg`.

1. **Launch a script.** On a local terminal, run `php artisan permits:walkthrough` from a current, locally bootstrapped GitHub checkout with Chromium and the PDF tools installed. Open the private URL it prints. On a supported Herd or hosted demo, sign in to Bagisto Admin, open **Permit Workflow → Commissioning guide**, choose a script, and select **Launch Walkthrough Companion**.
2. **Choose a walkthrough.** The [Standard staff-reviewed walkthrough](https://lgu-storefront.readthedocs.io/en/latest/companion-300/) uses a ₱300.00 sample total and one General receipt. The [Split-receipt walkthrough](https://lgu-storefront.readthedocs.io/en/latest/companion-325/) uses a ₱325.00 sample total and separate Engineering and Treasury receipts. It pauses for template review. To select it when launching from Terminal, run `PERMIT_COMPANION_SCRIPT=companion-325.yaml php artisan permits:walkthrough`.
3. **Present the steps.** Use **Play** for automatic advancement, **Pause** to explain a screen or edit a prefilled field, and **Next** to advance one step. At a scripted pause, choose **Play** to resume or **Next** to continue one step at a time. Move the panel by its header and expand **Step tutorial** for the current actor’s instructions.
4. **Follow the application through release.** Show commissioning, the applicant’s signed form, staff review, approved assessment, simulated QR Ph, paid Bagisto invoice, official receipts, and permit. Open the public verification page from the released permit QR.
5. **Repeat or finish.** Choose **Start over → Confirm start over** to open a fresh rehearsal store with the same script. Choose **Finish** when done. Keep raw captures in the local evidence folder.

Read the [ACME presenter guide](https://lgu-storefront.readthedocs.io/en/latest/acme-presenter/) for a browser-only demonstration. The sections below cover the quick preview, editable YAML, and automated Chromium verification.

### Lead the Business Permit walkthrough in Chromium

On a macOS Herd checkout at `http://lgu.test`, set `PERMIT_WALKTHROUGH_PREVIEW=true` in the local `.env`. With the live pilot and live QR Ph off, sign in as an administrator with full permissions and choose **Quick preview (4 steps)** in [Guided Commissioning](http://lgu.test/admin/permit-workflow/guide) for direct links to Guided Commissioning, Catalogue, and Fee rules. The panel moves with your mouse or keyboard. Use **Back**, **Next**, or **Jump to step**. **Start over** returns to Guided Commissioning and restores the tour examples without changing store records. The catalogue search and sample fee estimate have editable examples. The catalogue starts with an example search. Calculating the estimate and publishing fee rules remain separate actions.

Choose **Standard staff-reviewed walkthrough** or **Split-receipt walkthrough** under **Walkthrough script**, then select **Launch Walkthrough Companion**. The sample totals are ₱300.00 for the standard walkthrough and ₱325.00 for the split-receipt walkthrough, which pauses at template review. The viewer shows the selected script, and **Start over** keeps it selected. To switch scripts while a rehearsal is running, select the new script and confirm replacement on the guide. The viewer opens in a new tab on `lgu.test` using your Admin session while the disposable SQLite store starts. Bagisto relays the viewer privately to the local rehearsal process. Your existing store stays open in its Admin tab. Clicking the button again opens the current rehearsal. Use **Start over** in the viewer to begin with a fresh store. The button starts `php artisan permits:walkthrough` in the background. Startup output is in `storage/app/private/walkthrough-launch.log`.

Run `bin/lgu-permit-walkthrough` from a checkout with Composer dependencies, built workflow editor assets, Playwright Chromium, `pdftotext`, `pdftoppm`, and `zbarimg`. It opens a headed Chromium window on Guided Commissioning in a disposable SQLite store and builds a local upload ZIP. The [Companion YAML](https://github.com/3neti/lgu-storefront/blob/main/tests/Fixtures/blank-store-commissioning/companion.yaml) lists the fixture references, tasks, and actors.

Open **Walkthrough Scripts** from Guided Commissioning to edit a copy of either bundled script. **Validate and preview** checks the exact runner’s prerequisites and shows the step order and panel placement. It saves the draft for the current Admin session. **Launch validated draft** pins the saved YAML for that rehearsal and its resets. The bundled launch choices stay available on the guide. In the movable Companion panel, **Play** sits alongside **Next** and advances through the same actions. The browser viewer’s playback button controls the same run. The rehearsal fills the browser viewport by default. Open **Viewer controls** to show the status, guidance and mirrored controls. Choose **Enter full screen** there to hide the browser chrome when supported. **Pause** stops automatic advancement. Set `ui.playback.delay_ms` (250–30,000 ms) globally or on an individual step. Set `ui.playback.pause_on_entry: true` on a step to let the operator inspect it before resuming. Playback stops on the completion screen. Set `ui.controls.next: Next` as the script default. For a different label on the welcome screen, set `ui.controls.next` on the `welcome` step itself.

The manual Companion and Chromium use the same [version 2 script](https://github.com/3neti/lgu-storefront/blob/main/tests/Fixtures/blank-store-commissioning/companion.yaml). Each step defines its guidance and registered `next.action`. You can reorder independent commissioning actions, insert a `pause` before an action, supply sample values and repository fixtures, and override the panel or control labels per step. The fee draft and its publication stay together. Applicant, assessment, payment, and release actions follow their required order. An invalid script, unsupported action, or missing fixture fails before the viewer launches.

Set `PERMIT_COMPANION_SCRIPT` to the filename of a script in `tests/Fixtures/blank-store-commissioning` to select an alternate script. Confirmed **Start over** runs that same script against a fresh rehearsal store. The signature fixture is used in the specimen preview. Permit issuance uses the commissioned template. The four-step Quick preview stays separate. The full scripts show the itemized payment request with its simulated QR Ph, followed by the paid Bagisto invoice, official receipts, and released permit. The split-receipt walkthrough includes separate Engineering and Treasury receipt groups. Scroll the PDF previews to see all pages. YAML `show_document` selects a supported preview on its corresponding step, and the step’s `ui.playback.delay_ms` controls how long it stays on screen during playback.

Drag the Companion by its **Move panel** header to reposition it, or focus the header and use the arrow keys. Expand **Step tutorial** for instructions and context for the current task. Its position and tutorial visibility carry across staff and applicant screens.

Use **Next** to advance through the editable sample forms and staff handoffs. In the browser viewer, expand **Step guidance** for the current actor and instructions. After commissioning, walk through applicant registration, the paper-style form with two sample PDFs and a signature, the separate staff notifications and approvals, simulated QR Ph, the Bagisto invoice, and the official receipt and permit downloads. The sample PDF requirements apply to the disposable rehearsal. Expand **All tasks** to see your place in the walkthrough. To rehearse a different amount, edit the fee draft's `minor: 30000` to `minor: 32500` before choosing Next on the fee draft step. The normal Admin review and publish steps apply before the applicant starts.

Choose **Start over** in the browser viewer and confirm to discard the current rehearsal database and open a fresh blank SQLite store. The prior run's evidence remains in its own folder. Choose **Finish** or press Ctrl-C to close the rehearsal and remove its disposable database. The live pilot and live QR Ph stay off.

Use `bin/lgu-permit-walkthrough verify` to drive the same Companion controls in headless Chromium. It runs ₱300.00, confirms Start over, then edits the fee to ₱325.00 in the next store. Look in the printed evidence folder for both PDFs, recordings, and the step log for each run.

Set `PERMIT_WALKTHROUGH_ACTIONS` to a copy of the [Guided Commissioning shortcuts YAML](https://github.com/3neti/lgu-storefront/blob/main/tests/Fixtures/blank-store-commissioning/walkthrough.yaml) to hide named shortcuts. Omitted actions are visible. Normal permissions, forms, and workflow transitions still apply.

### Open the rehearsal in your current browser

Run `php artisan permits:walkthrough` and open the private loopback URL printed by the command. The viewer displays the actual rehearsal browser, including the movable panel, tutorials, and prefilled forms. Use **Next** in the viewer or the panel. At any step, **Start over** and its confirmation open a fresh SQLite store at the same viewer URL. **Finish** or Ctrl-C closes the session. The launcher keeps the captured files in the evidence folder printed in Terminal.

This mode runs on the local machine and uses simulated QR Ph. Keep its viewer URL private. It does not require ACME or any cloud database. Run `node tests/e2e-pw/browser-companion-acceptance.cjs` to test the ₱300.00 browser flow through release and Start over.

## Local verification, recovery, and upgrades

Use the following reference when verifying a release, testing a different database engine, or upgrading an existing instance.

### Run the ₱300.00 SQLite walkthrough in Chromium

From the installed `acme` directory, run the blank-store profile with Playwright Chromium and `pdftotext`, `pdftoppm`, and `zbarimg` available. The one-command install already builds the frontend assets. The profile creates a separate SQLite file and removes it after the run.

```sh
PERMIT_RECORDING_DB_DRIVER=sqlite PERMIT_RECORDING_FRESH_BOOTSTRAP=1 \
  PERMIT_RECORDING_PROFILE=blank-store bash tests/e2e-pw/record-permit-scenario.sh
```

The published `v0.1.5` release passed commissioning and staff review through permit release in Chromium. Three independent staff accounts prepared, verified, and approved the assessment. The workflow version and hash published in Admin matched the application through release. The approved assessment, confirmed simulated QR Ph payment, Bagisto order, and single paid invoice all matched at **₱300.00**.

The applicant downloaded the official receipt and released permit. The permit QR opened public verification, and a second customer was denied access to both downloads. The live pilot stayed inactive. The runner prints the evidence directory for local review.

### Rehearse with MySQL before cloud deployment

For local MySQL bootstrap, use an empty database, set `DB_CONNECTION=mysql`, configure its credentials in `SECRETS`, and set `database` in the manifest to the MySQL database name. Use the same build and bootstrap commands. For the ACME interruption and forward-migration rehearsal, use a local MySQL connection with permission to create and drop a disposable database.

```sh
PERMIT_RECORDING_DB_DRIVER=mysql PERMIT_RECORDING_FRESH_BOOTSTRAP=1 \
  PERMIT_RECORDING_PROFILE=blank-store PERMIT_RECORDING_BOOTSTRAP_RECOVERY=1 \
  bash tests/e2e-pw/record-permit-scenario.sh
```

The recovery profile resumes with the original manifest, issues a permit using simulated QR Ph, and applies a test-only forward migration. It compares the Admin account, app key, selected revisions, and issued permit before and after the migration.

### Run the ₱300.00 PostgreSQL walkthrough in Chromium

For a local PostgreSQL instance, install `pdo_pgsql`. Set `DB_CONNECTION=pgsql`, configure credentials for an empty dedicated database in `SECRETS`, and set `database` in the manifest to that database name. Use the `public` schema and the same build and bootstrap commands. Bootstrap needs a direct PostgreSQL connection to hold its advisory lock for the session.

From the installed release, build the frontend assets as above. Run the PostgreSQL blank-store profile with the same browser and PDF tools as the SQLite walkthrough. Supply `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD`, and the applicable `DB_SSLMODE` through the process environment for a local account that can create and drop disposable databases. `PERMIT_RECORDING_PG_MAINTENANCE_DATABASE` defaults to `postgres`.

```sh
PERMIT_RECORDING_DB_DRIVER=pgsql PERMIT_RECORDING_FRESH_BOOTSTRAP=1 \
  PERMIT_RECORDING_PROFILE=blank-store bash tests/e2e-pw/record-permit-scenario.sh
```

The published `v0.1.3` release passed fresh bootstrap and a safe rerun on PostgreSQL 17. The approved assessment, simulated QR Ph payment, Bagisto order, and single paid invoice reconciled at ₱300.00. Two independent PostgreSQL sessions waited for the same payment row lock, then returned the same receipt ID. Exactly one ₱300.00 receipt was stored. Both PDFs downloaded, the released permit QR opened public verification, and a second customer was denied access. The runner removes its database and prints the local evidence directory. Keep the live pilot inactive.

### Walk the principals through the local instance

Open the local Admin and storefront URLs printed by the bootstrap. Show Guided Commissioning and the published inputs, then apply as a citizen and follow the assessment, simulated payment, receipt, and permit release. Show the inbox, both PDF downloads, and public QR verification from the local browser. Keep the live pilot inactive and keep any recordings and captures local.

### Upgrade an existing local instance from `v0.1.0` to `v0.1.1`

This is the verified dependency-only upgrade to [`v0.1.1`](https://github.com/3neti/lgu-storefront/releases/tag/v0.1.1). Back up the existing database, `.env`, and instance storage. Pause the local web server and queue worker. Install the separate copy with the Composer command above using version `0.1.1` and a fresh directory name, then set `RELEASE_DIR` to its absolute path and open the existing `v0.1.0` instance directory. Keep the installed `.env`, app key, database, storage, and original manifest. The commands below apply the two changed Composer files from that release.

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
