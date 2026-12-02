# Kubernetes (Kustomize)

```
deploy/k8s/
  base/                 Deployment (php-fpm + nginx), Service, Ingress, backup CronJob + PVC, ConfigMaps
  overlays/dev/         local cluster: in-cluster MySQL, no TLS, throwaway passwords
  overlays/prod/        external MySQL, TLS ingress, pinned image tag
```

> **Status: rendered and schema-checked, not deployed.** `kubectl kustomize` renders all three
> and `kubeconform -strict` accepts every resource, but nothing has run on a cluster. The
> manifests also expect the production image from backlog task P6-1 (code, `vendor/` and
> `public/` baked in, non-root); until it is published the image reference will not start.

## What the pod does

1. Init container `assets` copies the image's `public/` into an `emptyDir` that nginx serves.
2. Init container `migrate` runs `php bin/migrate.php` (the migration is meant to be idempotent).
3. Containers `php` (php-fpm on :9000) and `web` (nginx on :8080) run in the same pod;
   nginx reaches php-fpm on `127.0.0.1:9000`. Liveness uses `/health`, readiness uses `/ready`
   (database check). All containers drop capabilities, run with a read-only root filesystem
   and `seccompProfile: RuntimeDefault`; the pod is `runAsNonRoot`.
4. `CronJob wyt-prune` runs `php bin/prune.php` daily at 03:10 (expired sessions, retention).
5. `CronJob wyt-backup` dumps the database daily at 03:30 to the `wyt-backups` PVC and keeps
   `CronJob wyt-weekly-report` (Mondays 07:00) emails the weekly report and `CronJob wyt-alerts` (every 10 min)
   raises offline alerts and emails pending ones; email needs `SMTP_HOST`, `MAIL_FROM`, `MAIL_TO` in the `wyt-config`
   ConfigMap (add them in your overlay): the weekly report job fails with a clear message without them, the alerts job then only raises UI alerts. Suspend the report job if you do not use email.
   14 days.

Settings are in the `wyt-config` ConfigMap (non-secret) and the `wyt-secrets` Secret
(`DB_PASS`, plus `MYSQL_ROOT_PASSWORD` for the dev database). The Secret is deliberately not in
the base; see `base/secret.example.yaml`.

## Try it locally (kind / k3d)

```sh
kind create cluster --name wyt
kubectl kustomize deploy/k8s/overlays/dev | kubectl apply -f -
kubectl -n wyt-dev rollout status deploy/wyt
kubectl -n wyt-dev port-forward svc/wyt 8081:80
curl -i http://127.0.0.1:8081/health
```

(The dev overlay also creates the Ingress for `wyt.localhost`; install an ingress controller if
you want to use it instead of port-forward.)

## Production

1. Create the namespace and Secret:

   ```sh
   kubectl create namespace wyt
   kubectl -n wyt create secret generic wyt-secrets --from-literal=DB_PASS='...'
   ```

2. Edit `overlays/prod/kustomization.yaml`: `DB_HOST`, the image tag (pin a release, not
   `latest`) and the two host names. Create the `wyt-tls` TLS Secret (or let cert-manager
   issue it by adding its annotations to the Ingress).
3. Create the database and user on your MySQL 8 server (name `wasted_youth_tracker`, user `wyt`).
4. `kubectl kustomize deploy/k8s/overlays/prod | kubectl apply -f -`

The web UI has no login of its own yet: protect the Ingress (for example with ingress-nginx
basic-auth annotations) until the parent login (P1-1) is available and enabled.

## Windows client download (optional, off by default)

Enable the component from your overlay to let parents download the installer from the app:

```yaml
components:
  - ../../components/client-msi   # PVC wyt-client mounted read-only at /srv/client, CLIENT_MSI_DIR set
```

The server never fetches the installer. Copy the file from the CI artifact
`wasted-youth-tracker-msi-UNSIGNED` into the PVC with a throwaway pod, e.g.
`kubectl -n wyt run msi-copy --image=busybox --overrides='<pod mounting claim wyt-client>' -- sleep 600`
then `kubectl -n wyt cp wasted-youth-tracker-X.Y.Z.msi msi-copy:/client/` and delete the pod
(the PVC is `ReadWriteOnce`: scale `wyt` to 0 first if it is scheduled on another node). Rendered
with `kubectl kustomize`, not applied on a cluster.

## Limits and follow-ups

- **Replicas.** Sessions are in the database (`SESSION_DRIVER=database`), so `replicas` can be raised;
  the manifests still ship `replicas: 1` with `Recreate` (not yet exercised on a cluster) - switch to
  `RollingUpdate` when you scale.
- File logs and the Twig cache default to `/tmp/wyt/...` on the pod's `emptyDir` `/tmp`; the real logs are
  the JSON lines on stderr. If a directory is not writable the startup check says which one.
- `base/files/default.conf.template` and `files/backup.sh` are copies of
  `deploy/nginx/default.conf.template` and `deploy/quadlet/backup.sh` (kustomize cannot read
  outside its directory). Keep them in sync.

## Verification status

The application image these manifests expect was verified in Docker (not Kubernetes) on
2026-12-01 with `server/scripts/verify-prod-image.sh`: non-root UID 10001, read-only root
filesystem, `/tmp` tmpfs, all capabilities dropped, `no-new-privileges`; migration, `/health`,
`/ready`, `/` and static assets worked and logs went to stderr (see `docs/operations.md`,
"Production image"). Still to be checked in a real cluster: the manifests themselves (applying,
probes, init copy of the assets into the `public` emptyDir, `runAsNonRoot`/`fsGroup` behaviour,
the migration Job ordering, Ingress and TLS, CronJobs).
