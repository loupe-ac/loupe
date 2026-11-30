---
title: "DigitalOcean App Platform"
description: "The deployment this project ships by default. DigitalOcean-specific throughout."
---


The deployment this project ships by default: a container image built locally
and pushed to GHCR, with infrastructure in `terraform/` — a thin root over the
shared module
[`terraform-digitalocean-symfony-app`](https://github.com/ubermuda/terraform-digitalocean-symfony-app),
pinned to a tag in `terraform/main.tf`.

The health check starts at `GET /livez` and moves to `GET /healthz` once the
database is reachable — see step 7 below. `/healthz` queries the database, and
on the first apply the app boots before trusted sources attach, so pointing at
it up front fails the deploy. `/livez` exists for exactly this window: it runs
with no security listener, renders no template and touches no database, so it
answers 200 as soon as PHP starts. Do not substitute `/login` — it renders
flag-gated social buttons, which is a database read on every request.

## Prerequisites

1. `doctl`, authenticated against the DigitalOcean account.
2. `terraform`.
3. Docker with `buildx` — App Platform runs **amd64**, so the image must be
   cross-built from an Apple Silicon workstation.
4. **A container registry you can push to.** The defaults name this project's
   own package, `ghcr.io/loupe-ac/loupe:prod`, which nobody else can write to.
   In the package setting "Manage Actions access", give the repository no
   write role, so that a CI run cannot overwrite the `prod` tag.
   Point the tooling at yours in both places, or the image you push is not the
   image App Platform pulls:

   ```bash
   export LOUPE_PROD_IMAGE=ghcr.io/you/loupe:prod   # just build-prod / push-prod / deploy
   ```

   and set `registry`, `image_repository`, `image_tag` (and `registry_type`, if
   not GHCR) in `terraform.tfvars` to match.
5. A **pull token** for that registry: for GHCR, a GitHub PAT with
   `read:packages`, supplied to Terraform as `"username:PAT"`. App Platform
   needs it to pull a private image.
6. **A Postgres cluster — bring your own, or let Terraform create one.** Either
   way `region` has no default and must be set.

   **Bring your own** (what this deployment does): Terraform creates a database
   and a user on a cluster that already exists, so `db_cluster_name` has no
   default either and `terraform apply` fails until you supply it.

   ```bash
   doctl databases create loupe-db --engine pg --region tor1
   doctl databases list      # the Name column is db_cluster_name
   ```

   **Or have the module create a dedicated one** — set `create_db_cluster = true`
   and leave `db_cluster_name` unset. The module creates a cluster named
   `loupe-db`, sizes it from `db_cluster_size` (default `db-s-1vcpu-1gb`) and
   `db_cluster_node_count` (default `1`), and manages its trusted sources
   **authoritatively** — the firewall resource replaces the whole list on every
   apply, so a rule appended by hand is dropped later, including the app's own.
   `just tf-db-bootstrap` detects this mode and runs its GRANT half only; to let
   your workstation reach the cluster for that step, put its address in
   `db_cluster_trusted_ips`, apply, run the recipe, then empty it and apply
   again. The cluster carries
   `prevent_destroy`, so `terraform destroy` refuses and so does flipping the
   flag back; `terraform state rm` is the deliberate override.

   **`db_cluster_region` is a datacenter slug (`tor1`), not App Platform's metro
   slug (`tor`).** They are different namespaces. Passing the wrong one plans
   cleanly and fails at apply, so the module validates its shape and warns when
   the two are not colocated.

7. **A Spaces access key pair**, generated under "Spaces Keys" in the control
   panel. Spaces authenticates with S3-style credentials rather than the API
   token, so Terraform needs both to create the export bucket. Export them as
   `SPACES_ACCESS_KEY_ID` / `SPACES_SECRET_ACCESS_KEY`. (Not needed if you set
   `create_export_bucket = false` and bring your own S3 bucket.)
8. **Optional: `sops` and `age`**, for the secret store. The store keeps the
   deploy secrets in `terraform/secrets.enc.yaml`, an encrypted file, so
   `terraform.tfvars` holds only values that are not secret. The `just tf-*`
   recipes and `just deploy` load the store for each command. With no store
   file, they run as before, and the secrets come from `terraform.tfvars` or
   from `TF_VAR_*` variables. The "Secrets" section of `terraform/README.md`
   gives the setup and the import steps.

## First deploy

The first deploy has a step that cannot be Terraformed: DigitalOcean exposes no
resource for a Postgres GRANT. Attaching to a cluster you already run adds a
second, appending trusted sources rather than declaring them, because a firewall
resource would cut off the sibling apps sharing that cluster.

```bash
# 1. Build and push the amd64 image. Export LOUPE_PROD_IMAGE first unless you
#    are pushing to this project's own package.
just push-prod

# 2. Optional: set up the secret store and put each secret in it, as the
#    "Secrets" section of terraform/README.md says:
#    printf '%s' "$VALUE" | bin/tf-secrets set TF_VAR_app_secret
#    Without a store, put the secrets in terraform.tfvars.

# 3. Create the infrastructure, including the export bucket. Leave
#    enable_predeploy_migrations OFF for now — the migration job cannot reach
#    the database until step 4.
just tf-init
just tf-apply

# 4. One-time database bootstrap: GRANT schema privileges to the app's user,
#    and — attach mode only — add this app plus your IP to the trusted sources.
just tf-db-bootstrap

# 5. Run migrations once, by hand. release.sh needs exactly three values.
#    There is no env-file template for this: docker/compose/prod.env.example
#    belongs to the single-host stack, which has no DATABASE_URL at all —
#    prod.yaml assembles one from POSTGRES_* against a `database` container
#    that does not exist here. Build the DSN from the managed cluster instead.
#    The connection string below is the cluster's DEFAULT user and database, so
#    substitute this app's own, which `just tf-output` reports as db_user and
#    db_name.
doctl databases connection "$(just tf-output -raw db_cluster_id)" --format URI

#    bin/tf-secrets exec puts TF_VAR_app_secret in the environment of the
#    inner shell only. `-e APP_SECRET` with no value makes docker read it from
#    that environment, so the value is not in a process argument. Without a
#    store, export TF_VAR_app_secret with the value from terraform.tfvars first.
bin/tf-secrets exec -- sh -c '
APP_SECRET="$TF_VAR_app_secret" exec docker run --rm \
    -e APP_ENV=prod \
    -e APP_SECRET \
    -e DATABASE_URL="postgresql://<db_user>:<password>@<host>:<port>/<db_name>?sslmode=require&serverVersion=16" \
    "${LOUPE_PROD_IMAGE:-ghcr.io/loupe-ac/loupe:prod}" docker/prod/release.sh'

# 6. Turn on automated migrations for every deploy afterwards:
#    set `enable_predeploy_migrations = true` in terraform.tfvars, then
just tf-apply

# 7. Now that the database is reachable, move the health check onto /healthz:
#    set `health_check_path = "/healthz"` in terraform.tfvars, then
just tf-apply
```

After the first apply, note the assigned `*.ondigitalocean.app` URL and set
`default_uri` to it in `terraform.tfvars` (or set `custom_domain` there and let
the module derive it). Set it in `terraform.tfvars`, not in `terraform/main.tf`,
where both are already wired to those variables. Without that, CLI- and worker-generated absolute URLs —
password reset links, data-export download links — point at the wrong host.

## Routine deploys

```bash
just deploy           # build amd64, push, create a deployment, wait for it to go live
just logs-prod        # tail production logs
just shell-prod       # shell into the prod image locally, for build debugging
```

With `enable_predeploy_migrations = true`, migrations run as a `PRE_DEPLOY` job
before the new containers roll.

## Upgrading to the port 8080 image

The image now listens on port 8080 alone, and Terraform sets `http_port = 8080`.
A deployment fails its health check when the image does not answer on the port of
the app spec. A `terraform apply` reuses the image that App Platform already
runs, so the running image must answer on both ports before you apply.
[Pull request 1737](https://github.com/loupe-ac/loupe/pull/1737) is the first
version that does. Upgrade in this order:

1. If your instance runs a version from before that pull request, check out
   commit `ddf353959` and run `just deploy`.
2. Check out the new version. Run `just tf-plan -out=deploy.tfplan`, check that
   the `http_port` of the web service changes to 8080, then run
   `just tf-apply deploy.tfplan`. Delete `terraform/deploy.tfplan`, because it
   holds your secrets.
3. Run `just deploy`.

Do not run `just deploy` before step 2.

## Infrastructure it creates

| Resource | What it is |
|---|---|
| **Web + worker services** | Two components from the same image; the worker is `enable_worker` / `worker_command` in `terraform/main.tf`. |
| **Postgres** | A per-app database and user on a managed cluster you already own, named by `db_cluster_name`. Terraform creates the database and the user; it never creates the cluster. |
| **Export bucket** | A DigitalOcean Spaces bucket plus a bucket-scoped access key, created by `terraform/spaces.tf` and wired in as ordinary `EXPORT_STORAGE_*` settings. |
| **Mercure hub** | A second service in the same app, run by the shared module when `mercure_jwt_secret` is set. |

## Rolling back

App Platform keeps previous deployments. Roll back through the DigitalOcean
console, or re-push a known-good image tag and deploy again. Note that the
default `image_tag` is a fixed `prod` — there is no per-release tag, so "the
previous image" is only recoverable through App Platform's own deployment
history. Building with
`LOUPE_PROD_IMAGE=<registry>/loupe:$(git rev-parse --short HEAD)` and setting
`image_tag` to match would make rolling the *code* back a one-command
operation.

**The schema is the other half, and it does not go back.** With
`enable_predeploy_migrations = true` the migration job runs on the rollback
deploy as well, and it never migrates down — the database stays at the newest
schema it has reached. So a rollback is safe across releases that only
*expanded* the schema, and unsafe across one that dropped, renamed or narrowed
something: the old image would run against a schema missing what it reads.
[Running migrations](../migrations.md#a-release-may-only-expand-the-schema)
carries the rule releases are written to follow, and the two options when you
need to go back past a release that broke it.

An image from before
[pull request 1737](https://github.com/loupe-ac/loupe/pull/1737) does not listen
on port 8080, so it fails the health check of the current app spec.

