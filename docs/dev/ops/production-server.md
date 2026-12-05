# Production web server (nginx) and post-pull checklist

**Procedure status:** Verified on production on 2026-11-21 (incident fix below). The vhost excerpts are the shape of the live file; the live file on the server is the source of truth.

Production runs on a CloudPanel server. The app lives in `/home/central_control/htdocs/central-control.turbosoftspace.com` and its vhost is `/etc/nginx/sites-enabled/central-control.turbosoftspace.com.conf`. nginx serves tenant images straight from disk, so PHP and Varnish never see image requests. This page explains how that works, the 2026-11-21 incident where every tenant image returned 404, and what to do after every `git pull` so it does not happen again.

## How tenant images are served

Uploads live per tenant under `storage/tenant<id>/app/...` (stancl/tenancy filesystem suffix, see `filesystem` in [config/tenancy.php](../../../config/tenancy.php)). The repository tracks a symlink `public/tenant-storage` that must point at `../storage` on the server, so the files are reachable from the document root. A second, untracked `tenant-storage` symlink exists at the project root on the server.

The vhost turns the request host into a tenant key, then looks the file up on disk:

| Request | File nginx tries, in order |
| --- | --- |
| `/images/<path>` | `public/tenant-storage/tenant<key>/app/images/<path>`, then `public/images/<path>`, then 404 |
| `/storage/images/<path>` | rewritten to `/images/<path>` |
| `/storage/<path>` | `.../tenant<key>/app/<path>`, then `.../tenant<key>/app/public/<path>`, then `public/storage/<path>`, then 404 |
| `/tenant-storage/...` | `internal` only: never served to the public directly |

On the 8080 backend block the last fallback is `/index.php?$args` instead of 404.

### Tenant key: map the host, do not cut the subdomain

The first version of the vhost took the first label of the host (`kofe2` from `kofe2.turbosoftspace.com`). That breaks for a store on its own domain: `kofe-coffeeshop.com` gives `kofe-coffeeshop`, and there is no `storage/tenantkofe-coffeeshop`. The vhost now uses a `map` (it must sit outside the `server` blocks, at the top of the vhost file, because `map` is only allowed in the `http` context):

```nginx
map $host $tenant_key {
    default "";
    # <subdomain>.turbosoftspace.com -> tenant id = subdomain
    ~^(?<sub>[^.]+)\.turbosoftspace\.com$  $sub;
    # custom store domains -> their tenant id
    kofe-coffeeshop.com      kofe2;
    www.kofe-coffeeshop.com  kofe2;
}
```

**Every time a store gets its own domain, add a line for it here** (and for `www.` if used), in addition to adding the domain in `/central` ([Adding a store domain](deployment.md#adding-a-store-domain)). Without the line the storefront loads but every product image is a 404 on that domain.

### Image locations in the vhost

The same four locations exist in the 443 block and in the 8080 backend block. The excerpt below shows `disable_symlinks off;`, the 2026-11-21 fix, but **CloudPanel's vhost editor rejects it** ("disable_symlinks is not allowed", seen 2026-12-02) and the live vhost no longer has it. Images therefore depend on the symlink owner ([step 2 below](#what-the-script-does)):

```nginx
location ^~ /tenant-storage {
    internal;
}

location ^~ /images/ {
    disable_symlinks off;
    add_header Access-Control-Allow-Origin "*";
    expires max;
    access_log off;
    try_files /tenant-storage/tenant$tenant_key/app$uri $uri =404;       # 8080 block: ... $uri /index.php?$args;
}

location ^~ /storage/images/ {
    rewrite ^/storage/images/(.*)$ /images/$1 last;
}

location ^~ /storage/ {
    disable_symlinks off;
    add_header Access-Control-Allow-Origin "*";
    expires max;
    access_log off;
    try_files /tenant-storage/tenant$tenant_key/app$uri /tenant-storage/tenant$tenant_key/app/public$uri $uri =404;
}
```

The 443 block also adds the `alt-svc` header on these locations; the 8080 block does not.

### CloudPanel can overwrite manual edits

The vhost file contains CloudPanel template placeholders (root, certificates, logs, PHP-FPM port). The fix was made directly in `/etc/nginx/sites-enabled/...`. If anyone saves the vhost from the CloudPanel UI, CloudPanel writes its own copy over the file and the `map` and `disable_symlinks off;` lines can disappear. The `disable_symlinks` line cannot be added back through the panel, which rejects it. Keep the CloudPanel vhost editor in sync with the file (paste the same changes there), and after any change made in the panel run the [post-pull checks](#after-every-git-pull-on-production) below.

### Stray commas in server names

`server_name` takes names separated by spaces only. A comma is read as a host name of its own:

```nginx
server_name central-control.turbosoftspace.com kofe2.turbosoftspace.com , kofe-coffeeshop.com;   # wrong: "," is a name
server_name central-control.turbosoftspace.com kofe2.turbosoftspace.com kofe-coffeeshop.com;     # right
```

`/etc/nginx/sites-enabled/central.turbosoftspace.com.conf` still has `server_name central.turbosoftspace.com , shawrma-moods.com , ...`, which prints `conflicting server name ","` on every `nginx -t`. It is harmless today but hides real warnings; remove the commas in both server blocks (and in CloudPanel's copy).

## Incident 2026-11-21: every tenant image returned 404

**Symptom.** Product and site images returned 404 on `kofe-coffeeshop.com`. `kofe2.turbosoftspace.com` looked fine, but only because the browser had the images cached; it was broken too.

**What it was not.** The `map $host $tenant_key` was already correct: `kofe-coffeeshop.com` mapped to `kofe2`.

**Root cause.** The nginx error log showed:

```text
[crit] openat() ".../public/tenant-storage/tenantkofe2/app/images/..." failed (40: Too many levels of symbolic links)
```

The global nginx config has `disable_symlinks if_not_owner from=/home/;`. With that setting nginx only follows a symlink when the link and its target have the same owner. After the previous deploy the project files, including the `public/tenant-storage -> ../storage` symlink, were owned by `central_control`, while `storage/` and everything in it is owned by `turbosoftspace-central-control` (the web user the app writes uploads as). nginx refused to follow the link, so every `try_files` candidate under `tenant-storage` failed and every image became 404 on every domain.

**Fix.**

1. Immediate: give the symlinks the same owner as the storage directory (`-h` changes the link itself, not its target):
   ```bash
   cd /home/central_control/htdocs/central-control.turbosoftspace.com
   sudo chown -h turbosoftspace-central-control:turbosoftspace-central-control public/tenant-storage tenant-storage
   ```
2. Durable: added `disable_symlinks off;` to the four tenant-storage locations (`/images/` and `/storage/`, in both the 443 and 8080 blocks). A deploy that recreates `public/tenant-storage` under another owner no longer breaks images. This did not last: CloudPanel later rewrote the vhost without it and does not allow it back (2026-12-02), so the symlink owner is the only protection again. Backup of the previous vhost: `central-control.turbosoftspace.com.conf.bak-20261121173736`, next to the live file.

**Verification done.** `nginx -t` passed and nginx was reloaded. `kofe2.turbosoftspace.com` and `kofe-coffeeshop.com` returned `200 image/webp` on 443 and on the 8080 backend, for both site images and product images; `/storage/images/...` returned 200; a missing image returned a clean 404. The symlink ownership was then broken again on purpose to simulate a redeploy, and images still returned 200. A public request through real DNS (`https://kofe-coffeeshop.com/images/...`) returned `200 image/webp`. No `Too many levels of symbolic links` errors after the reload.

## Incident 2026-12-05: 419 on tenant admin login

**Symptom.** Submitting the store admin login form on `https://kofe-coffeeshop.com/admin/login` returned 419 «Page Expired». `POST /livewire/update` returned 419 on every tenant domain.

**Root cause.** `AppServiceProvider` registered the Livewire update route (`livewire/update`) with tenancy middleware only when the request host was not a central domain. `deploy.sh` runs `php artisan optimize` from the CLI, where the host is `localhost`, which is in `tenancy.central_domains`. So the route cache held `livewire/update` with only `web`. The login page itself initialises tenancy, so its session and CSRF token live in the tenant database (`SESSION_DRIVER=database`). The Livewire POST did not initialise tenancy, read the session from the central database, found nothing and failed the CSRF check.

**Fix.** `livewire/update` and the Livewire file preview route are now always registered with `web`, `universal` and `InitializeTenancyByDomain`, whatever the host that boots the app. The `universal` group lets the same route serve central domains (the `/central` panel) without a tenant. `tests/Feature/Routing/TenantAwareLivewireRoutesTest.php` boots the app like the console does and fails if the route loses its tenancy middleware.

**Rule.** Never decide which routes or route middleware exist from `request()` (host, scheme, headers) inside a service provider. Route caching runs in the CLI and freezes whatever the CLI request produced. Use the `universal` middleware group for routes shared by central and tenant domains.

**Check after a deploy.**

```bash
php artisan route:list --path=livewire/update -v
```

The output must list `universal` and `Stancl\Tenancy\Middleware\InitializeTenancyByDomain` under `livewire/update`.

## After every git pull on production

**Procedure status:** Verified on production on 2026-12-02 (server layout read over SSH; the script was tested against a copy of that layout, not yet run on production).

Run [`deploy.sh`](../../../deploy.sh) from the project directory, logged in over SSH as `central_control`. It does the `git pull` itself and then every release step, so you do not run `git pull` first:

```bash
cd /home/central_control/htdocs/central-control.turbosoftspace.com
./deploy.sh
```

| Option | Use it when |
| --- | --- |
| *(none)* | Normal release: pull the current branch, then all steps |
| `--no-pull` | The code is already where you want it (for example after a manual `git pull`) |
| `--build` | Force a frontend build even if no frontend file changed |
| `--down` | A migration locks large tables: the site shows the maintenance page while migrations run. Payment webhooks get 503 during that time |

The script stops at the first failing step and prints the line that failed. Read the error, fix it, and run it again: every step is safe to repeat.

### Server facts the script depends on

Read on 2026-12-02. If one of them changes, update the script.

| Fact | Value | Why it matters |
| --- | --- | --- |
| SSH / code user | `central_control` (primary group `turbosoftspace-central-control`), no sudo | The script runs git, composer, npm and artisan as this user |
| Web user (PHP-FPM pool, queue workers) | `turbosoftspace-central-control` | Must be able to write everything the script creates |
| Shared group | `turbosoftspace-central-control`, directories `770`, files `660` | The script runs with `umask 007` and makes leftover files group-writable |
| PHP / Composer / Node | PHP 8.4 (`/usr/bin/php`), Composer 2 (`/usr/local/bin`), Node 20 | The frontend is built on the server |
| Symlink owner | `public/tenant-storage` and `tenant-storage` owned by `turbosoftspace-central-control` (same as `storage/`) | Required by nginx `disable_symlinks if_not_owner` unless the vhost has `disable_symlinks off;` |
| Branch | `refactoring` | The script pulls whatever branch is checked out |
| Queue workers | Supervisor program `laravel-worker` (4 processes, `queue:work database`) | `supervisorctl` needs sudo, so the script uses `php artisan queue:restart` |
| Scheduler | cron line for `central_control` (below) | Without it `payments:reconcile`, `pos:alert-stuck-orders` and scheduled notifications never run |

Scheduler cron (`crontab -e` as `central_control`; `umask 007` keeps log files writable by the web user):

```text
* * * * * cd /home/central_control/htdocs/central-control.turbosoftspace.com && umask 007 && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### What the script does

1. **Pull.** If a tracked file has a local edit, it stops before touching anything, so nobody's server-side change is lost. It marks `public/tenant-storage` with `git update-index --skip-worktree`, so git neither resets the server's link nor reports it as modified. It resets any leftover generated `bootstrap/cache/*.php`, runs `git pull --ff-only`, then starts the freshly pulled copy of itself for the remaining steps.
2. **Symlinks.** `public/tenant-storage` and the root `tenant-storage` must point at `../storage`. The script leaves a correct link alone and recreates only a wrong one. It warns when a link's owner differs from the owner of `storage/`: nginx then refuses the link and every tenant image is a 404 ([incident above](#incident-2026-11-21-every-tenant-image-returned-404)). `central_control` cannot change the owner, so run the `chown -h` the warning prints as root. On 2026-12-02 the first run of the script reset and recreated the link as `central_control`, CloudPanel had dropped `disable_symlinks off;` from the vhost, and every image returned 404 until root ran that `chown -h`.
3. **`composer install --optimize-autoloader`.** Dev packages stay installed: creating a store runs `DatabaseSeeder`, which uses model factories. The debug bar only switches on when `APP_DEBUG=true`.
4. **Frontend.** Runs `npm run build` only when something under `resources/js`, `resources/css`, `package*.json` or the Vite, TypeScript and Tailwind configs changed since the last build. The last built commit is stored in `storage/app/deploy/frontend-commit`. It runs `npm ci` first when `package*.json` changed or `node_modules` is missing. `public/build` is not in git.
5. **Migrations, all three scopes:** `migrate`, `tenants:migrate` and `tenants:plugin:migrate`, each with `--force`. `tenants:plugin:migrate` is easy to forget and is required: on 2026-11-21 the POS job failed with `MissingAttributeException` on `branches.pos_api_key` because the PosIntegration plugin migration had not run. `config/essentials.php` makes models strict in every environment, so a missing column throws instead of returning null.
6. **Caches:** `plugin:discover`, `optimize:clear`, `optimize`. If `optimize` fails, the caches are cleared again and the script warns instead of stopping, because the migrations already ran.
7. **`queue:restart`.** Supervisor restarts each worker after its current job, so the workers pick up the new code ([Queue, workers and scheduler](queue-and-workers.md)).
8. **Permissions.** Gives the group write access to any file or directory this user owns under `storage/`, `bootstrap/cache/`, `public/build/` and `public/vendor/`.
9. **Checks.** Prints a warning, without failing, when `https://central-control.turbosoftspace.com/up` is not 200, the scheduler cron is missing, or `APP_DEBUG` is on. It also prints the number of failed jobs. Override the checked URL with `DEPLOY_CHECK_URL`.

**Turning on the stuck POS order email alert** (once): add `POS_STUCK_ALERT_EMAIL` and the Gmail `MAIL_*` keys to `.env` ([Operations › Stuck POS order email alert](operations.md#stuck-pos-order-email-alert)), then run `./deploy.sh`. Its `migrate` step creates the central `pos_stuck_order_alerts` table and its `optimize` step caches the new `.env` values. If the code is already deployed, `./deploy.sh --no-pull` does the same. Check with `php artisan pos:alert-stuck-orders --dry-run`.

Only one deploy runs at a time (lock file `storage/app/deploy/deploy.lock`). Never run the script as `root`: files root creates cannot be written by the site.

### Checks the script does not do

- **nginx.** Only needed after a vhost change: `sudo nginx -t && sudo systemctl reload nginx` (needs a sudo user). `nginx -t` must say `syntax is ok` and `test is successful`. A `conflicting server name ","` warning means a stray comma in a `server_name` ([see above](#stray-commas-in-server-names)).
- **Images on every domain** after a vhost or symlink change:
  ```bash
  IMG=/images/products/<a real file>.webp
  for host in kofe2.turbosoftspace.com kofe-coffeeshop.com; do
    curl -sk -o /dev/null -w "$host 443:  %{http_code} %{content_type}\n" "https://$host$IMG"
    curl -s  -o /dev/null -w "$host 8080: %{http_code} %{content_type}\n" -H "Host: $host" "http://127.0.0.1:8080$IMG"
  done
  ```
  Every line must be `200 image/...`. Use a private browser window when checking in a browser: a cached image hides a 404.
- **Smoke test:** one storefront loads with images, and an admin can sign in at `/admin`. The full list is in [Deployment › Release procedure](deployment.md#release-procedure).
