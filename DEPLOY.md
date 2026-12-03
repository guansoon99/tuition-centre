# Deployment

Target: a single small VPS (DigitalOcean Singapore, Contabo, or similar), for a few thousands active students — PHP serves
only HTML, and files stream from Cloudflare R2 rather than the droplet. See
[Sizing](#sizing) for the measurements behind that.

## First run: DigitalOcean + Cloudflare, when the domain is the client's

The rest of this document is organised by topic. This section is the order to
do it in the first time, written for the actual situation: **the domain is
registered by the client, not by you.** Everything is arranged so that you
build and test the whole site on your side, and the client performs exactly
one action at the end — changing nameservers — after which it is simply live.

Each step links to the detail below; nothing here repeats it.

The trick that makes one-touch possible is a **Cloudflare Origin Certificate**
instead of Let's Encrypt. Certbot needs the domain to already resolve to your
droplet before it will issue anything, which would force a scramble the moment
the client flips DNS. An Origin Certificate is issued from the Cloudflare
dashboard with no DNS validation, because you control the zone in your own
account — so TLS can be installed and tested before the domain resolves at
all. Its one condition is that the site must stay proxied through Cloudflare
(orange cloud); browsers do not trust it directly.

### Phase A — the server. Nothing here needs the domain.

**A1. Create the droplet.** Ubuntu **24.04 LTS**, Singapore, **1 GB / 1 vCPU**
to start — [Sizing](#sizing) has the measurements, and if you outgrow it you
need more vCPU, not RAM. Add your SSH key at creation. Also attach a
**Reserved IP** (free while attached): point everything at that, and you can
rebuild or resize the droplet later without touching DNS.

**A2. First login, swap, firewall.**

```bash
ssh root@<reserved-ip>
adduser deploy && usermod -aG sudo deploy
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy
```

A 1 GB box has no swap, and the OOM killer takes MySQL first when an image
upload spikes — [Sizing](#sizing) covers why uploads set the RAM floor:

```bash
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

```bash
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw enable
```

⚠️ `allow OpenSSH` **before** `enable`, or you are locked out of your own
droplet and the only way back is the DigitalOcean web console.

**A3. Stack, database, app.** Follow
[Server prerequisites](#server-prerequisites),
[PHP-FPM tuning](#php-fpm-tuning-etcphp83fpmpooldwwwconf),
[OPcache](#opcache--verify-its-actually-on) and [App deploy](#app-deploy), in
that order. OPcache is not optional reading — every performance figure in this
document assumes it.

MySQL needs a database and user before `php artisan migrate` will run:

```bash
sudo mysql -e "CREATE DATABASE tuition CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sudo mysql -e "CREATE USER 'tuition'@'localhost' IDENTIFIED BY '<a long random password>';"
sudo mysql -e "GRANT ALL PRIVILEGES ON tuition.* TO 'tuition'@'localhost'; FLUSH PRIVILEGES;"
```

**A4. nginx on port 80, and test on the bare IP.** Install the server block
from [Nginx](#nginx-etcnginxsites-availabletuition) with `server_name` set to
the client's domain, but skip the certbot line at the end of that section.

To log in over plain HTTP for this test only, set in `.env`:

    APP_URL=http://<reserved-ip>
    SESSION_SECURE_COOKIE=false

then `php artisan config:cache`. Without that the session cookie is never
sent back over HTTP and login bounces you to `/login` forever, with nothing
in the log. **Both settings are reverted in B4** — do not forget.

Browse to `http://<reserved-ip>`, log in, create a course, upload a PDF,
confirm it round-trips through R2. This is the moment to find problems: no
client involved, nothing public yet.

### Phase B — Cloudflare. Still entirely your side.

**B1. Add the domain to your Cloudflare account.** You do not need to own it.
Cloudflare hands you two nameservers and a live DNS editor immediately;
nothing has to resolve yet. Keep the nameservers for Phase C.

Do this **while the domain is still live at the client's current provider**,
because Cloudflare scans and imports the records it finds. Then open the DNS
tab and check the import yourself. ⚠️ If the domain carries email, the MX and
TXT records must be present here before the client flips — a nameserver change
moves *all* DNS, and missing MX means mail stops arriving with no error
anywhere. This is the one step that can hurt the client rather than you.

**B2. Add the A records, proxied from the start.**

    A   @      <reserved-ip>    (orange cloud ON)
    A   www    <reserved-ip>    (orange cloud ON)

Orange from the outset is safe here precisely because there is no certbot
step that needs to reach the origin directly.

**B3. Origin Certificate on the droplet.** Cloudflare → SSL/TLS → Origin
Server → Create Certificate. Accept the defaults (RSA, 15 years, the domain
and `*.domain`). Save the two blocks it shows you to
`/etc/ssl/cloudflare/origin.pem` and `/etc/ssl/cloudflare/origin.key` on the
droplet (`chmod 600` the key), then add a second server block alongside the
port-80 one:

```nginx
server {
    listen 443 ssl http2;
    server_name your-domain.tld www.your-domain.tld;
    ssl_certificate     /etc/ssl/cloudflare/origin.pem;
    ssl_certificate_key /etc/ssl/cloudflare/origin.key;

    # ... everything from the port-80 block below this line, unchanged ...
}
```

and turn the port-80 block into a redirect:

```nginx
server {
    listen 80;
    server_name your-domain.tld www.your-domain.tld;
    return 301 https://$host$request_uri;
}
```

`sudo nginx -t && sudo systemctl reload nginx`. Then Cloudflare → SSL/TLS →
set the mode to **Full (strict)**. ⚠️ Not "Flexible": that has Cloudflare
speak HTTP to the origin, the origin redirects to HTTPS, and you get an
infinite redirect loop that looks like an application bug.

**B4. Revert the test settings from A4.**

    APP_URL=https://your-domain.tld
    SESSION_SECURE_COOKIE=true

then `php artisan config:cache`.

`APP_URL` also decides which host names the app answers to
(`App\Http\Middleware\TrustHosts`): its host and the www / non-www twin.
A request for any other name gets a 400. So if the site moves to a new
domain, change `APP_URL` with the DNS, or every page is refused.

Every HTML page also carries a Content-Security-Policy
(`App\Http\Middleware\SecurityHeaders`), and browsers post what it blocks to
`/api/csp-report`, which writes a `Content-Security-Policy blocked something`
warning to `storage/logs/laravel.log`. If a page stops working after a change
and the log shows it, `CSP_MODE=report` in `.env` (then `config:cache`) makes
the browser only report, until the policy is fixed. `CSP_MODE=off` removes it.

**B5. Trust Cloudflare's proxy, and only Cloudflare's.** Behind the proxy
every request arrives from a Cloudflare IP with the real details in
`X-Forwarded-*` headers. `App\Http\Middleware\TrustProxies` has to be told
to believe them, or two things break quietly:

- `$request->ip()` is Cloudflare's edge IP, not the student's. The login
  throttle keys on it (`LoginRequest::throttleKey()`), so the five-attempt
  lockout collapses into a bucket shared by everyone behind that edge.
- `$request->secure()` is false, so `SecurityHeaders` never sends HSTS.

Both are already wired; production just has to turn them on. In `.env`:

    TRUSTED_PROXIES=cloudflare

then `php artisan config:cache`. That expands to the edge ranges in
`app/Support/CloudflareIps.php` (`config/trustedproxy.php` documents the other
values). Staging and local leave it unset and trust nothing, which is right
for a box that faces the internet directly.

Then close the other half. Trusting the header is only safe if nobody but
Cloudflare can send it, so replace the `Nginx Full` rule from A2 with the
Cloudflare ranges alone:

```bash
sudo ufw delete allow 'Nginx Full'
for ip in $(curl -s https://www.cloudflare.com/ips-v4) $(curl -s https://www.cloudflare.com/ips-v6); do
    sudo ufw allow proto tcp from "$ip" to any port 80,443
done
sudo ufw reload
```

The two settings are only safe together: trust without the firewall lets a
direct caller forge the address the login lockout is keyed on; the firewall
without trust leaves every student sharing the edge's address.

**B6. Rehearse the real domain before anyone else can see it.** On your own
machine, add to the hosts file:

    <reserved-ip>   your-domain.tld www.your-domain.tld

Now `https://your-domain.tld` in your browser hits your droplet directly with
the Origin certificate (expect a browser warning — it is not trusted outside
Cloudflare, which is the point). Log in, click through a course, upload a
file. Remove the hosts entry afterwards.

**B7. Cache, bypass and WAF rules** — [Cloudflare CDN/WAF](#cloudflare-cdnwaf-free-tier).
Read the bypass list carefully: `/announcement-images/*` is authorised per
user, and caching it serves one student's image to another.

### Phase C — the client's one action

Send the client the two Cloudflare nameservers from B1 and ask them to set
those at their registrar. That is the entire request. Nothing else is needed
from them, then or later.

Propagation is usually minutes, sometimes hours. Confirm with
`dig +short NS your-domain.tld` returning the Cloudflare pair, then
`https://your-domain.tld` from a machine with no hosts entry. Cloudflare's
Universal SSL for the edge is issued automatically once the nameservers land —
nothing for you to do.

### Phase D — after it is live

The nightly orphan sweep is not optional — see the cron entry under
[Server prerequisites](#server-prerequisites). Create the first admin user
and work through the [Going live checklist](#going-live-checklist).

### The four orderings that cost an evening

| Do this | Before this | Or else |
| --- | --- | --- |
| `ufw allow OpenSSH` | `ufw enable` | Locked out of the droplet |
| Check MX/TXT in Cloudflare's DNS tab | Client flips nameservers | Client's email stops |
| SSL mode **Full (strict)** | Anyone visits | Infinite redirect loop |
| Revert `SESSION_SECURE_COOKIE=true` | Client flips nameservers | Session cookie sent in the clear |

## Server prerequisites

**Use Ubuntu 24.04 LTS.** Not for any deep technical reason — Debian is
slightly lighter and just as capable — but because when something breaks at
11pm, the search result that matches your error will have been written for
Ubuntu. At this scale that is worth more than the differences between distros.

⚠️ **24.04 specifically, not 22.04.** The PHP version is the whole reason:

| | Ships PHP |
| --- | --- |
| Ubuntu 22.04 LTS | 8.1 — `apt-get install php8.3-fpm` fails outright |
| **Ubuntu 24.04 LTS** | **8.3** — everything below just works |

On 22.04 you would need `sudo add-apt-repository ppa:ondrej/php` first, which
is a well-maintained third-party repo but one more thing to trust and keep
current. 24.04 avoids it entirely, and is supported to 2029.

```bash
# Ubuntu 24.04 LTS
sudo apt-get update
sudo apt-get install -y nginx mysql-server certbot python3-certbot-nginx \
    php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml \
    php8.3-curl php8.3-zip php8.3-intl php8.3-gd php8.3-bcmath \
    unzip git
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
```

**No Redis, no supervisor, no queue worker.** Cache and sessions use the
`file` driver — on a single app server that's a sub-millisecond file op the OS
page-caches — and `app/Jobs` is empty, so `QUEUE_CONNECTION=sync` is correct
and a worker would idle forever. The one thing people expect to be queued and
isn't: student Excel imports run inline in `ImportStudentsController`. Fine at
a few hundred rows; queue them if they ever grow enough to risk a timeout.

Revisit only if you add a second app server (`file` cache and sessions are
per-box) or a genuine background job. `.env.production.example` records the
same decision.

⚠️ There _is_ scheduled work, and it is not optional:
`submissions:sweep-orphans` runs nightly — see [Uploads](#uploads-two-paths).
It needs one cron entry and no daemon:

```bash
sudo crontab -e -u www-data
# * * * * * cd /var/www/tuition && php artisan schedule:run >> /dev/null 2>&1
```

Verify with `php artisan schedule:list`. Without this, abandoned uploads
accumulate in R2 forever and nothing will ever report it.

## Sizing

Measured on this app, one course page with 72 materials:

```
wall 29.6 ms · CPU 29.2 ms · 44 MB peak RAM
```

Wall time ≈ CPU time, so requests are **CPU-bound**, not waiting on I/O — vCPU
count sets your throughput ceiling.

⚠️ **These figures assume OPcache is on.** They were measured with the files
already compiled, which is the state OPcache maintains. On a box without it,
every request re-compiles and the numbers below do not apply — see
[OPcache](#opcache--verify-its-actually-on). Verify it first; everything here
is conditional on it.

The exception is image uploads — GD decodes to an uncompressed bitmap, so an
8 MP phone photo peaks around **104 MB** in a single worker. That, not page
serving, is what sets the RAM floor.

| Droplet           | Workers | Throughput   | Verdict                            |
| ----------------- | ------- | ------------ | ---------------------------------- |
| 512 MB / 1 vCPU   | 3       | ~40/s        | ✗ one photo upload can OOM the box |
| **1 GB / 1 vCPU** | **8**   | **~40–50/s** | ✓ fine for a few hundred students  |
| 2 GB / 2 vCPU     | 16      | ~80–100/s    | comfortable                        |

1 GB budget: Ubuntu 120 + MySQL 300 + nginx 15 + (8 × 35) 280 ≈ **715 MB**,
leaving ~300 MB for upload spikes.

Note **1000 registered students is not 1000 requests/second.** A class of 50
opening the app together is ~10 req/s; 300 students within 10 seconds is ~30.
Only a simultaneous refresh by everyone at once would saturate a single vCPU.

Resizing a droplet takes minutes, so start small and move up on real traffic
rather than guessing. If you do outgrow 1 GB, you need **more vCPU** — RAM
won't be the thing that ran out.

## PHP-FPM tuning (`/etc/php/8.3/fpm/pool.d/www.conf`)

For **1 GB / 1 vCPU** — do not use 40 children on a small box, the workers
alone would exceed RAM and start swapping:

```
pm = dynamic
pm.max_children = 6
pm.start_servers = 2
pm.min_spare_servers = 2
pm.max_spare_servers = 3
pm.max_requests = 500
```

Measured on the production droplet: a worker is **58 MB** resident, not the
35 first assumed, so 6 is the honest figure for 1 GB — 348 MB of workers
beside MySQL (~160 MB with `performance_schema = OFF`, ~400 MB without) and
~120 MB for the OS and nginx, leaving room for an image upload. Scale
`pm.max_children` with RAM at roughly `(available MB) / 60`. Each request renders Blade — file
streaming happens at Cloudflare R2, not here.

## OPcache — verify it's actually on

**Do not treat this as optional tuning.** Without OPcache, PHP re-parses and
recompiles every file of Laravel plus the app on _every single request_. It is
not a percentage improvement — it is the difference between the throughput
figures in [Sizing](#sizing) being real and being fiction.

Measured on this app, same page, same machine:

```
first request in a process (must compile)  217.4 ms
subsequent requests (already compiled)      25.6 ms
```

php-fpm **without** OPcache pays something close to that first number on every
request; **with** it, close to the second. Not all 192 ms is recoverable —
some is Laravel's first-request bootstrapping rather than compilation — but
the bulk is.

Real-world confirmation: the Windows staging box has no OPcache and serves
traffic with `php artisan serve` (PHP's single-threaded dev server), so
requests queue behind each other. It spends **~430 ms of server time on a
login page** (TTFB 0.65 s minus 0.22 s of network). That is what a no-OPcache
PHP box looks like — don't carry any of that configuration over to Linux.

Debian/Ubuntu ship it enabled (`/etc/php/8.3/fpm/conf.d/10-opcache.ini`), so
installing `php8.3-fpm` should be enough — but confirm rather than assume,
because when it's missing there is no error, just a slow site:

```bash
php -m | grep -i opcache            # must print: Zend OPcache
php -i | grep opcache.enable        # must be On/1
```

If it's absent: `sudo apt-get install -y php8.3-opcache`.

Worth setting explicitly in `/etc/php/8.3/fpm/conf.d/10-opcache.ini` — the
defaults are sized for a small app and Laravel has a lot of files:

```ini
opcache.enable=1
opcache.memory_consumption=192      ; MB of compiled bytecode
opcache.max_accelerated_files=20000 ; Laravel + vendor exceeds the 10k default
opcache.validate_timestamps=0       ; never stat files for changes — see below
```

`validate_timestamps=0` is the fast setting but means **PHP will not notice
edited files**. That's correct for production and requires
`sudo systemctl reload php8.3-fpm` as part of every deploy — which the update
procedure below already does. Leave it at `1` if you ever edit files directly
on the server.

## Uploads: two paths

Student submissions upload **directly to R2** — the browser asks for a signed
URL (`submissions.presign`), PUTs the file to Cloudflare, then tells the app
about it (`submissions.register`). The bytes never touch this server.

That matters for two reasons. **Cloudflare's free and Pro plans cap a proxied
request body at 100 MB**, and no server-side setting can raise it — Business is
200 MB, so paying does not meaningfully help. And a proxied upload occupies a
PHP-FPM worker for the whole transfer, so on a 1 vCPU box a few concurrent
uploads would stall page rendering for everyone.

**A proxied fallback still exists** (`submissions.upload`) and is a real
production path, not just a dev convenience: some school and corporate networks
block unfamiliar hostnames, and a student whose network blocks the R2 endpoint
would otherwise have no way to submit at all. The browser falls back to it
automatically on any transport failure. It is subject to every cap below.

### Cap chain — keep these consistent

The binding constraint is whichever is _lowest_. Get this wrong and students
hit an opaque wall:

| Layer                 | Setting                      | Value             |
| --------------------- | ---------------------------- | ----------------- |
| Cloudflare (free/Pro) | —                            | 100 MB, immovable |
| nginx                 | `client_max_body_size`       | 96M               |
| PHP                   | `post_max_size`              | 96M               |
| PHP                   | `upload_max_filesize`        | 50M               |
| App                   | `materials.max_file_size_mb` | 50 (default)      |

#### Setting the PHP limits

Write the settings to their own file rather than editing `php.ini` — a package
upgrade can replace `php.ini`, and it will not touch this:

```bash
sudo tee /etc/php/8.3/fpm/conf.d/99-uploads.ini > /dev/null <<'INI'
; Ceiling for one file. Must be >= the app's max_file_size_mb.
upload_max_filesize = 50M
; Ceiling for the WHOLE request body, not one file. Must exceed
; upload_max_filesize with room for multiple files plus form fields.
post_max_size = 96M
max_file_uploads = 20
INI

# Same file for the CLI SAPI, purely so the verification below is meaningful.
sudo cp /etc/php/8.3/fpm/conf.d/99-uploads.ini /etc/php/8.3/cli/conf.d/99-uploads.ini

sudo systemctl restart php8.3-fpm
```

Verify:

```bash
php -i | grep -E '^(post_max_size|upload_max_filesize)'
```

⚠️ **`php -i` reads the CLI configuration, not FPM's.** The two SAPIs load
different `conf.d` directories, so checking the CLI value proves nothing about
the process actually serving requests — which is why the copy above exists. If
you skip that copy, this check will happily report values your site is not
using. To confirm what FPM itself loaded, restart it and check
`journalctl -u php8.3-fpm --since '1 min ago'` for configuration errors.

#### Why `post_max_size` in particular

**Do not leave it at PHP's 8M default.** It is the setting whose failure mode
is worst, because it does not produce an error a student can act on.

When a request body exceeds `post_max_size`, PHP discards the **entire** body
before any application code runs. Measured on PHP 8 with `post_max_size=8M`
and `upload_max_filesize=2M`:

| Upload                                 | `$_FILES`                     | Result                                           |
| -------------------------------------- | ----------------------------- | ------------------------------------------------ |
| 5 MB — over `upload_max_filesize` only | entry present, `error: 1`     | Recoverable: Laravel can report "file too large" |
| 12 MB — over `post_max_size`           | **empty**, `$_POST` empty too | **419 Page Expired**                             |

In the second row the CSRF token is gone with the rest of `$_POST`, so
Laravel's `VerifyCsrfToken` middleware rejects the request before validation
ever runs. The student waits through the whole upload and is told their _page
expired_. Nothing is written to the application log, because the request never
reached the application.

Keep `post_max_size` comfortably above `upload_max_filesize`, and keep both
under nginx's `client_max_body_size`.

The direct-to-R2 path is subject to none of the above — the bytes never reach
PHP. Its ceiling is R2's own **5 GiB** single-part limit, and the app's
`max_file_size_mb` is what actually governs. These limits bind only the
proxied fallback, which is exactly when a student is most likely to be on a
constrained network already.

### R2 does not enforce a signed content length

Verified against a live bucket, not assumed. A presigned PUT comes back with
`X-Amz-SignedHeaders=host` — the host and nothing else. A URL signed for 100
bytes accepted a 5,009-byte body and returned 200.

So the size and MIME type sent to the presign endpoint only filter honest
clients. Anyone willing to script a PUT can send whatever they like to a URL
they were legitimately issued. `SubmissionController::register()` is what
actually enforces both, by `HEAD`ing the stored object and sniffing its
leading bytes — and deleting it when either fails.

The consequence worth knowing: an oversized object **does briefly exist** in
the bucket before it is rejected. It is removed within the same request when
the browser calls register, and by `submissions:sweep-orphans` if it never
does. Storage is metered, so a determined student could waste some until the
nightly sweep. Bounded and cheap, but not zero.

### Orphaned objects

A direct upload can succeed at R2 and then never be registered — closed tab,
dropped connection. Nothing on this server observes that, so there is no error
to catch; the object is simply there, referenced by nothing. This is the one
genuine cost of direct uploads, and `submissions:sweep-orphans` (nightly, see
[prerequisites](#server-prerequisites)) is the only thing that cleans them up.

```bash
php artisan submissions:sweep-orphans --dry-run   # safe: lists, deletes nothing
```

It skips anything younger than 24h so an in-flight upload is never deleted out
from under a student.

## App deploy

```bash
cd /var/www
git clone https://github.com/your/tuition-lms tuition && cd tuition
cp .env.production.example .env
# Edit .env: APP_KEY (php artisan key:generate), DB creds, R2 creds
composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=RolesAndPermissionsSeeder --force
# Required. UPLOADS_DISK defaults to `public` and .env.production.example
# keeps it there, so branding — the site logo and banner slides — is written
# to storage/app/public and served through this symlink. Skip it and those
# images 404 with nothing in the log to say why. (Private files are a
# different disk: FILESYSTEM_DISK=r2 covers PDFs, submissions and
# announcement images, and never touches this symlink.)
php artisan storage:link
php artisan config:cache route:cache view:cache
sudo chown -R www-data:www-data storage bootstrap/cache
```

That last `chown` is not cosmetic, and it applies to every artisan command
you ever run on the box by hand, not just this first batch. Artisan run as
root leaves root-owned files under `storage/` — compiled Blade views, and
the cache entry `backup:run`'s `withoutOverlapping()` uses as its mutex —
which www-data then cannot write: a page 500s on the next view recompile,
and the nightly backup fails to take its lock and silently never runs. Day
to day, run artisan as the web user (`sudo -u www-data php artisan …`);
`deploy/update.sh` is the deliberate exception and chowns after itself.

## Nginx (`/etc/nginx/sites-available/tuition`)

```nginx
server {
    listen 80;
    server_name your-domain.tld;
    root /var/www/tuition/public;

    index index.php;
    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    client_max_body_size 96M;  # see Uploads — must stay under Cloudflare's 100M

    # Compression. Ubuntu's nginx.conf already sets `gzip on`, which covers
    # text/html — but gzip_types is commented out there, so CSS and JS ship
    # uncompressed unless they are listed here. Measured on this app's build:
    #
    #   calendar.js   228.6 KB -> 68.1 KB   (3.4x)
    #   app.css        41.4 KB ->  7.4 KB   (5.6x)
    #   flatpickr.js   49.6 KB -> 14.4 KB   (3.4x)
    #   app.js         46.1 KB -> 16.5 KB   (2.8x)
    #
    # /build/ is cached for a year, so this is a first-visit cost — but that
    # first visit is the one on a school connection.
    gzip on;
    gzip_vary on;                # cache the Vary: Accept-Encoding header
    gzip_min_length 1024;        # below this the header costs more than it saves
    gzip_proxied any;
    gzip_comp_level 5;           # past ~6 the CPU is not worth the extra bytes
    gzip_types
        text/css
        text/plain
        text/xml
        application/javascript
        application/json
        application/xml
        image/svg+xml;
    # text/html is compressed by `gzip on` itself and must NOT be listed —
    # nginx warns "duplicate MIME type" if it is.

    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_read_timeout 300;
    }

    # Vite content-hashes these (app-CDOQqzMD.js), so the filename changes
    # whenever the contents do. That makes a year safe — and correct, since a
    # shorter TTL just makes returning students re-download identical bytes.
    location ^~ /build/ {
        expires 1y;
        add_header Cache-Control "public, immutable";
        access_log off;
    }

    # Everything else static. Note webp: the material icons are webp, and
    # leaving it out of this list silently excludes them from caching.
    location ~* \.(js|css|png|jpg|jpeg|gif|webp|avif|ico|svg|woff2?|ttf)$ {
        # App routes can end in an image extension too — embedded lesson media
        # lives at /courses/{id}/media/{folder}/{file}.webp and is served by
        # Laravel after an authorisation check. Serve from disk only when the
        # file exists; otherwise hand the request to Laravel. Without this
        # every such image was a bare nginx 404 (found in production 2026-09-08).
        try_files $uri /index.php?$query_string;
        expires 1M;
        add_header Cache-Control "public";
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/tuition /etc/nginx/sites-enabled/
sudo certbot --nginx -d your-domain.tld
```

## Cloudflare R2 — one bucket, never public

Everything a user uploaded lives in a single bucket that has **no public
access at all**: material PDFs, student submissions, lesson images and video,
announcement images. Each is reached through a controller that authorises the
caller and then redirects to a signed URL valid for 15 minutes.

⚠️ **Never enable public access on this bucket** — no custom domain, no
`r2.dev` subdomain. R2 exposes a bucket **all-or-nothing**; there is no
per-object or per-prefix visibility. One domain here publishes every student
submission it holds, at a URL whose shape is guessable
(`/submissions/{course}/{material}/{user}/{uuid}.pdf`).

### Branding is not in R2

The site logo, banner slides and course banners stay on this server's own
disk (`UPLOADS_DISK=public`), served by nginx via the `storage:link` symlink.

They render *before* login, so they cannot be gated. Putting them in R2 would
mean either a second bucket, or making this one public — and the second is
what the warning above forbids. Keeping them local sidesteps the question.

The trade-off: they do not survive a server rebuild. They are a logo and a few
banners, so re-uploading is a small price against publishing schoolwork. An
`r2_public` disk already exists in `config/filesystems.php` if you later add a
second app server, where local files stop being shared between them.

### Setup

1. Create the bucket in the Cloudflare dashboard.
2. Generate an R2 API token (Account → R2 → Manage R2 API tokens) with
   **Object Read & Write**. Admin permissions let it create and delete
   *buckets*, which this app never does.
3. Set `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_ENDPOINT` and
   `R2_BUCKET` in `.env` — see `.env.production.example`.
4. Confirm public access is **off**: bucket → Settings → Public access should
   show no connected domain and r2.dev not allowed. A bucket is private by
   default, so this is normally just a check.
5. **CORS is required.** Student submissions and teacher video PUT straight
   from the browser to R2 via signed URLs. Without CORS every direct upload
   fails and silently falls back to the slower proxied path — which still
   works, so the misconfiguration is easy to miss. Bucket → Settings → CORS:

    ```json
    [
        {
            "AllowedOrigins": ["https://your-domain.tld"],
            "AllowedMethods": ["PUT"],
            "AllowedHeaders": ["content-type"],
            "MaxAgeSeconds": 3600
        }
    ]
    ```

    `AllowedOrigins` must match the browser's origin exactly — scheme, host and
    port. `http://` and `https://`, and `www` and bare, are different origins.
    Add staging as a second entry rather than replacing production.

6. Verify:

    ```bash
    php artisan storage:check
    ```

### Confirming the bucket really is private

There is no public/private toggle to read — private is the absence of a
public domain, not a setting. To check from outside, request an object with no
credentials:

```bash
curl -s -o /dev/null -w '%{http_code}
'   "https://<account_id>.r2.cloudflarestorage.com/<bucket>/<any-key>"
```

A private bucket answers **400/403** (`InvalidArgument`/`Authorization`). A
200 means public access is enabled and student work is exposed.

## Cloudflare CDN/WAF (free tier)

- Proxy the apex/subdomain through Cloudflare (orange cloud).
- SSL/TLS mode: Full (strict).
- Cache rule — **`/build/*` for 1 year**. Those filenames are content-hashed,
  so a new deploy produces new URLs and stale bytes are impossible.
- Cache rule — 1 month for `*.css`, `*.js`, `*.woff2`, `*.ttf`, `*.png`,
  `*.jpg`, `*.svg`, **`*.webp`**, `*.ico`.
  ⚠️ `webp` is easy to forget and matters here: the material icons are webp, so
  omitting it excludes the most-requested images on every course page.
- Bypass cache on `/admin/*`, `/teach/*`, `/account*`, `/login`, `/logout`,
  `/materials/*`, and **`/announcement-images/*`**.
  ⚠️ That last one is not decoration. Announcement images are authorised
  per-user through `User::visibleAnnouncements()`, and the URL contains only
  the announcement id — so a cached response would be served to users who are
  not permitted to see it.
- WAF: enable "Bot Fight Mode" and the OWASP Core ruleset on the free plan.
- Rate limit `/login` to 10 req/min per IP.

### Don't enable "Cache Everything"

The rules above are safe because Cloudflare's default cache level only caches
by file extension and never caches a response carrying `Set-Cookie` — and
Laravel sets a session cookie on every response. A "Cache Everything" rule
removes both protections at once.

Every HTML page here is per-user: `/` renders differently signed in, and
course pages depend on enrolment. Caching HTML at the edge would serve one
student's page to another. There is no version of this worth the risk.

### Video — do NOT add `*.mp4` to the rules above

It looks like the obvious next entry in the cache list. It is the one
extension that belongs nowhere, and the reason changed once lesson media went
private.

**1. It would match nothing.** Teacher video goes to R2 via `CourseMedia`, so
it is never served from this droplet. A `*.mp4` rule on your own zone has
nothing to act on.

**2. It cannot be cached anywhere else either.** Video is served through
`CourseMediaController`, which authorises the viewer and redirects to a signed
R2 URL. Cloudflare's docs are explicit that "presigned URLs work with the S3
API domain and cannot be used with custom domains", and caching only applies to
custom domains — so the two are mutually exclusive by construction, not by
configuration.

That is a deliberate trade. Access control was worth more than caching here:
the Moodle install this replaces gates course files behind a login, and serving
them publicly would have been a downgrade. The cost is small at this geography
— an uncached fetch travels Kuala Lumpur → Cloudflare backbone → R2 in
Singapore, a short hop that adds milliseconds, and R2 egress is $0 either way.

If students outside the region ever enrol, that calculus shifts. Getting
caching back **with** access control then means Cloudflare Pro plus WAF HMAC
token validation, or a Worker in front of the bucket — not making the bucket
public.

⚠️ Video is capped at **500 MB** (`CourseMediaController::MAX_VIDEO_MB`),
checked in the browser before the upload starts and again on the stored object.
It used to be unbounded, which was never true in practice — the proxied path
simply failed at whatever limit it hit first.

### How much is the CDN actually buying you?

Be clear-eyed: **it can only ever cache static assets**, because none of the
HTML is cacheable and every user upload is behind a signed URL. Your entire
cacheable payload is four content-hashed build files plus a handful of icons —
small, and already served once per student per deploy.

The CDN is worth configuring for TLS, WAF, login rate-limiting and DDoS
absorption. It is not what makes the app fast. [OPcache](#opcache--verify-its-actually-on)
and direct-to-R2 uploads are, and both are settled elsewhere in this document.

## Going live checklist

- [ ] `APP_DEBUG=false` and `APP_ENV=production` in `.env`
- [ ] `APP_KEY` set
- [ ] `php artisan migrate --force` ran without error
- [ ] An admin user exists (`php artisan tinker` → `User::factory()->create([...])->assignRole('admin')`)
- [ ] PDF upload, view, signed-URL download all work end to end with a real R2 bucket
- [ ] **A student submission uploads directly to R2** — watch the browser
      Network tab and confirm the PUT goes to `*.r2.cloudflarestorage.com`, not
      to your own domain. If it posts to `/assignments/*/upload` instead, the
      direct path failed and it fell back silently; check the bucket CORS
      policy first
- [ ] An oversized file is refused _before_ the upload starts, not after
- [ ] `php artisan storage:check` passes. Do this before the first upload of
      anything
- [ ] **The R2 bucket has no public access** — no connected domain, r2.dev not
      allowed. Confirm from outside with an unauthenticated request; it must
      answer 400/403, never 200:

      curl -s -o /dev/null -w '%{http_code}
'         "https://<account_id>.r2.cloudflarestorage.com/<bucket>/anything"

- [ ] The site logo and banners load on the login page — those come from this
      server's disk, so `php artisan storage:link` must have run
- [ ] `php artisan schedule:list` shows `submissions:sweep-orphans`
- [ ] `php artisan submissions:sweep-orphans --dry-run` runs without error
      against the real bucket
- [ ] `php -m | grep -i opcache` prints "Zend OPcache" — do this FIRST, the
      sizing assumptions depend on it (see the OPcache section)
- [ ] Nothing is being served by `php artisan serve` — nginx owns port 80/443
- [ ] Cloudflare is in front (DNS resolves to Cloudflare IPs)
- [ ] HTTPS via certbot, auto-renew installed
- [ ] `php artisan backup:run --dry-run` reports a dump, and
      `php artisan schedule:list` shows `backup:run` — see [Backups](#backups)
- [ ] **Restore one backup onto a scratch database before going live.** An
      untested backup is a hypothesis

## Queue worker

The student import runs as a queued job (`App\Jobs\ImportStudents`) on the
database queue, so it is bound by neither PHP-FPM's request limit nor
Cloudflare's 100-second one. That needs one worker process, always on:

```bash
install -m 0644 /var/www/tuition/deploy/tuition-queue.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now tuition-queue
systemctl is-active tuition-queue      # active
```

`deploy/phase-a.sh` does this on a fresh box; `deploy/update.sh` runs
`php artisan queue:restart` after every deploy so the worker picks up the
new code (it holds the old code in memory until it exits; systemd restarts
it). The worker's own output goes to `storage/logs/queue.log`; a job that
throws lands in `failed_jobs` (`php artisan queue:failed`).

**If the worker is down**, imports sit at "Waiting for the import worker"
on `/import-students`, and the page says so after a minute. Nothing is
lost: `systemctl start tuition-queue` and the queued import runs.

`QUEUE_CONNECTION=database` in `.env` is what sends jobs to the worker.
Staging keeps `sync`, where the job runs inside the request instead — the
same code path, without the worker.

## Backups

`php artisan backup:run`, scheduled nightly at 02:30 by the same `schedule:run`
cron as the orphan sweep. Nothing else to install.

It writes **to R2**, not to the droplet. That distinction is the whole point: a
backup in `/var/backups` shares the fate of the machine it protects. It covers
the common failure — a course deleted by mistake, a migration gone wrong — and
none of the total ones: disk failure, the droplet being destroyed, a
compromise that wipes local files too. Those are the cases you keep backups
for.

**With a backup bucket (recommended).** Set these in `.env` and the dump goes
to a bucket of its own, together with a copy of every uploaded file
(submissions, material PDFs, lesson media under `files/r2/`; the homepage
pictures, banner slides and logo from this server's disk under `files/public/`):

```
BACKUP_R2_BUCKET=tuition-backup
BACKUP_R2_ACCESS_KEY_ID=...
BACKUP_R2_SECRET_ACCESS_KEY=...
# BACKUP_R2_ENDPOINT defaults to R2_ENDPOINT (same Cloudflare account)
```

Create the bucket in Cloudflare → R2, then an API token with **Object Read &
Write on that bucket only**. The point is a second key: if the site's R2 key
leaks, or a bug deletes files, the backups aren't reachable with it. File
copies are incremental (only new files each night) and are never deleted, so
something removed from the site can still be restored. Then
`php artisan config:cache` and `php artisan backup:run` once to copy
everything that exists today.

**Without one** (no `BACKUP_R2_BUCKET`): the database only, into `backups/` in
the site's private bucket, as before. Uploaded files are then not backed up
anywhere: R2 files exist only in R2, public pictures only on this server.

It holds rows, not files, so a dump stays small: a few hundred KB today, and
still modest at a few thousand students.

```bash
php artisan backup:run --dry-run   # report, upload nothing
php artisan backup:run --keep=30   # change retention from the default 14 days
```

Old backups are pruned by the same command, so they do not accumulate. At
current data volumes a dump is a few hundred KB, so a fortnight costs a
fraction of a cent in R2 storage.

The command **refuses to run** when `FILESYSTEM_DISK` is not R2/S3, rather than
quietly writing a backup onto the same disk it is meant to protect.

### Restoring

```bash
# List what is available.
php artisan tinker --execute="print_r(Storage::disk('r2')->files('backups'));"

# Pull one down, then restore it.
php artisan tinker --execute="file_put_contents('/tmp/db.sql', Storage::disk('r2')->get('backups/db-<stamp>.sql'));"
mysql tuition < /tmp/db.sql

```

⚠️ **A backup you have never restored is a hypothesis.** Do the restore once,
onto a scratch database, before you need it — that is when you find out the
dump was empty, or the credentials were wrong, or the cron never fired.

## Update procedure (zero-ish downtime)

```bash
cd /var/www/tuition
git fetch && git reset --hard origin/main
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan cache:clear        # AFTER migrate — see note below
php artisan config:cache route:cache view:cache
sudo systemctl reload php8.3-fpm
```

**Why `cache:clear` belongs there:** the application cache stores serialised
Eloquent models, and a serialised model carries the attribute set it had when
it was written. Deploy a migration that adds or renames a column and any warm
entry deserialises without it — reads return `null` rather than the real
value, silently, until that entry's TTL expires. Clearing straight after
`migrate` closes the window.

`config:cache` / `route:cache` / `view:cache` do **not** cover this. They
rebuild framework caches; the application cache is separate and untouched by
them.

## Local dev

SQLite + file cache — no MySQL needed. Path differences are summarised in
`dev_environment.md` in the project memory.

### Start every shell with `dev.ps1`

```powershell
. .\dev.ps1
```

**This is not optional any more.** It used to be a convenience that loaded
`./php.ini` for `intl` and `pdo_sqlite`; since the Laravel 13 upgrade it also
selects the interpreter, and the app will not boot without it.

The machine-wide `php` is 8.1, which the other Laravel 10 projects use. Laravel
13 requires `^8.3`, so `dev.ps1` prepends a PHP 8.3 install to `PATH` **for that
shell only** — every other project keeps 8.1. It prints which interpreter
resolved, so a glance at the banner tells you whether the shell is set up.

Skip it and you get two errors that look unrelated but are the same cause:

```
PHP Warning: Unable to load dynamic library 'zip' ...
Composer detected issues in your platform: ... requires ">= 8.3.0". You are running 8.1.31.
```

The first is because 8.1 has zip compiled in and ships no `php_zip.dll`, so the
`extension=zip` line that 8.3 needs cannot load. The second is Composer's
platform check. Both mean: wrong PHP, dot-source the script.

`extension=zip` matters more than it looks — `ZipArchive` backs the teacher's
"download all submissions" archive, and `.xlsx` is a zip container, so the
student import and all three Excel exports depend on it too.

If a newer PHP is ever installed, put it in one of the folders `dev.ps1`
already looks for (`C:\Program Files\php84`, `php8.4`, `C:\tools\php84`, then
the 8.3 equivalents) and it will be picked up with no edit.

Note the local disk cannot presign, so student uploads take the proxied
fallback path in dev. The direct-to-R2 path only exercises against a real
bucket — see the going-live checklist.
