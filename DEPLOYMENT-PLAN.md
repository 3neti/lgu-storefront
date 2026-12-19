# LGU deployment and commissioning implementation plan

## Goal

Ship one Composer release for multiple independently operated LGU instances. The default target is a local instance on the DevOps workstation for commissioning and a principal walkthrough. The local workstation uses `composer create-project` followed by `composer lgu:bootstrap`. For Laravel Cloud, a controller deploys the exact same release and invokes the same bootstrap on the target. Both paths return the Admin URL, the release identity, and the next action for the operator. [Operator cheat sheet](GETTING-STARTED.md)

The published Composer package and local bootstrap are available. The Cloud controller uses `x-deploy` to validate and preview MySQL and PostgreSQL deployments. Explicit apply provisions and deploys with resumable local state. Optional commissioning runs remote bootstrap after exact-release verification. Guided Commissioning handles municipal imports and publication in Bagisto Admin.

## Ownership

| Component | Responsibility |
|---|---|
| Composer project release | Distribute the application, locked dependencies and release assets from an identified source revision. Validate a fresh `create-project` on the published package. |
| `3neti/x-deploy` | Consume a tagged release for the lockfile manifest, configured compatibility checks and sanitized deployment evidence. Verify compatibility against LGU's own lockfile. Leave registry reporting disabled initially. |
| LGU bootstrap | Validate host inputs, initialize or resume installation, check LGU runtime readiness, apply eligible commissioning inputs and report unresolved Admin work. |
| LGU deployment controller | Validate and compile instance inputs, manage Cloud resources and exact-release deployment, persist state, and call the remote bootstrap. |
| Bagisto Admin | Review, publish and select municipal configuration, assign staff, and manage service visibility and readiness. |

`x-deploy:commission` currently runs its compatibility checker over a lockfile manifest. LGU owns database, queue, scheduler, assets, and municipal readiness checks. Adapt x-PayOut's two entry points, resumable state, and separation of secrets and evidence. Reuse LGU's existing imports and domain services for municipal configuration. [x-deploy README](/Users/rli/PhpstormProjects/packages/x-deploy/README.md) · [x-PayOut deployment guide](/Users/rli/PhpstormProjects/x-PayOut/DEPLOY.md)

## Delivery and acceptance

### 1. Package and bootstrap one local instance

- Establish a publishable Composer project package and exact release version. Build or verify the storefront, Admin and Monaco assets from the tracked inputs. Record the source revision and lockfile hashes.
- Version the instance manifest. Validate the instance identity, target URL, database identity and referenced inputs before mutation. Accept a separate secret source and emit sanitized evidence. Provision a unique initial Admin credential through the configured secret source or a protected one-time setup flow.
- Track first installation, resume and upgrade explicitly. Prove the target is empty before initialization. The bundled Bagisto installer wipes tables and regenerates the application key, so prefer an LGU-owned migration and base-seeding path that does not wipe the target. Preserve keys, accounts and data across resume and upgrade. Use forward migrations for upgrades.
- Verify the expected database and installed release, writable storage, asset availability, worker execution and the existing instant reconciliation schedule. Provide read-only status and preflight checks. Prevent overlapping bootstrap runs for the same instance.

**Acceptance** — Install from an exact release into a fresh local MySQL database and print the local storefront and Admin URLs. Rerun without duplicating data or changing credentials. Interrupt and resume a run. Reject first-install attempts against a populated or wrong database and prove that an upgrade retains data and the application key.

### 2. Make commissioning resumable

- Validate file formats and fingerprints before import. Reuse existing catalogue, classification, question, workflow, fee and template services. Record draft, published and selected states separately.
- Run imports in dependency order. Preview or stage inputs that require operator review. Keep staff memberships explicit. Report missing roles or templates and other blockers with the corresponding Guided Commissioning destination.
- On an identical retry, reuse the resolved records. For a changed input, preview and publish a new revision through the appropriate flow. Preserve existing application pins and approved amounts.
- Report **Ready for Admin review** when operator decisions remain and **Commissioned** after configured technical and municipal readiness checks pass. Keep development authority and QR Ph fixtures isolated from live setup.

**Acceptance** — Commission a clean Riverglen instance, correct an invalid input and resume, verify distinct draft and selected states, and run a simulated transaction through Bagisto invoice, receipt, permit download and public QR. Repeat for a second LGU and verify that neither instance can read or alter the other's documents or settings.

### 3. Add the optional Laravel Cloud deployment path

- Add the proposed controller command with separate manifest, secrets, compiled configuration, state and evidence paths. Start with validate and preview commands. Require explicit apply and commission options for the corresponding mutations.
- Provision or rediscover the intended resources, persist their identities as work succeeds, verify the exact deployed revision remotely, then invoke the bootstrap when commissioned by the operator. Stop if identity cannot be established unambiguously.
- Record the final Admin URL and readiness result. Preserve the prior working release until replacement acceptance. Treat schema compatibility and database recovery separately from switching the code release.

**Acceptance** — Deploy one disposable Cloud instance, resume after an interruption without duplicate resources, verify the exact deployed release and remote runtime, then complete the same commissioning and simulated checkout checks. Keep the live pilot inactive throughout this work.

**Start with slice 1.** Prove the local install and use slice 2 to demonstrate Guided Commissioning, application review, simulated QR Ph, receipting, permit release, and downloads to principals. Cloud provisioning follows as an explicit choice.
