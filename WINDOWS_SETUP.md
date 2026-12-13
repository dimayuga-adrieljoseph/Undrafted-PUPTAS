# Native Windows Setup Guide (PUPTAS)

This guide covers running **PUPTAS** natively on Windows (PHP + Composer + Node.js) while using **MySQL in Docker** (recommended) or a local MySQL installation.

---

## 1. Prerequisites

Install the following on your Windows machine:

| Tool | Minimum Version | Notes / Download |
|---|---|---|
| **Git for Windows** | Latest | https://git-scm.com/download/win |
| **PHP** | 8.2+ | https://windows.php.net/download (or via **Laragon** / **XAMPP**) |
| **Composer** | 2.x | https://getcomposer.org/download/ |
| **Node.js & npm** | Node 20+ / npm 10+ | https://nodejs.org/ |
| **Docker Desktop** | Latest | https://www.docker.com/products/docker-desktop/ *(for MySQL in Docker)* |

### Required PHP Extensions
Open your `php.ini` (find its path with `php --ini`) and make sure these extensions are uncommented (no leading `;`):

```ini
extension=curl
extension=fileinfo
extension=gd
extension=mbstring
extension=openssl
extension=pdo_mysql
extension=zip
```

> **Tip (Symlinks on Windows):** Enable **Developer Mode** in *Windows Settings → System → For developers* so `php artisan storage:link` works without needing an Administrator PowerShell window.

---

## 2. Clone the Repository

```powershell
git clone <your-repo-url>
cd Undrafted-PUPTAS
```

---

## 3. Set Up MySQL on Docker

You have two easy ways to run MySQL 8.0 in Docker while keeping the Laravel app native on Windows.

### Option A: Use the existing `docker-compose.yml` (Recommended)
The repository's `docker-compose.yml` already defines a `mysql` service with a persistent volume (`mysql_data`). Start **only** the MySQL container from the repo root (`Undrafted-PUPTAS`):

```powershell
docker compose up -d mysql
```

*(Optional)* If you also want Redis for queues/caching/sessions:
```powershell
docker compose up -d mysql redis
```

Check that MySQL is healthy:
```powershell
docker compose ps
```

**Connection details from `docker-compose.yml`:**
- **Host:** `127.0.0.1`
- **Port:** `3306`
- **Database:** `puptas`
- **Username:** `puptas_user`
- **Password:** `secret`
- **Root Password:** `rootsecret`

### Option B: Standalone `docker run`
If you prefer a standalone container outside Compose:

```powershell
docker run -d `
  --name puptas_mysql `
  -e MYSQL_DATABASE=puptas `
  -e MYSQL_USER=puptas_user `
  -e MYSQL_PASSWORD=secret `
  -e MYSQL_ROOT_PASSWORD=rootsecret `
  -p 3306:3306 `
  -v puptas_mysql_data:/var/lib/mysql `
  mysql:8.0
```

> **Port 3306 conflict?** If you already have XAMPP/Laragon/MySQL running locally on port `3306`, either stop the local MySQL service or map Docker to `3307:3306` and set `DB_PORT=3307` in `puptas/.env`.

---

## 4. Install App Dependencies

Move into the Laravel project directory (`puptas`):

```powershell
cd puptas
composer install
npm install
```

---

## 5. Configure Environment (`.env`)

Create `.env` from `.env.example` and generate your application key:

```powershell
Copy-Item .env.example .env
php artisan key:generate
```

Open `puptas/.env` and update the database section to match the Docker MySQL container:

```env
APP_URL=http://localhost:8000
FRONTEND_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=puptas
DB_USERNAME=puptas_user
DB_PASSWORD=secret
```

*(Optional)* If you also started the `redis` container and want to use Redis instead of `sync`/`array`/`file`:
```env
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

---

## 6. Initialize Database, OAuth Keys, and Storage

Run these commands inside `Undrafted-PUPTAS\puptas`:

```powershell
php artisan migrate
php artisan db:seed        # Optional: seed sample data
php artisan passport:keys
php artisan storage:link
```

---

## 7. Run the App Locally

### All-in-One Command (Recommended)
`puptas/composer.json` includes a `dev` script that starts the Laravel server, queue listener, and Vite dev server together:

```powershell
composer dev
```

### Or Run in Separate PowerShell Terminals
```powershell
# Terminal 1 — Laravel backend
php artisan serve

# Terminal 2 — Vite frontend (hot reload)
npm run dev

# Terminal 3 — Queue worker (needed if QUEUE_CONNECTION=redis)
php artisan queue:listen --queue=high,emails,default --tries=1

# Terminal 4 — Laravel Reverb WebSockets (only if testing real-time updates)
php artisan reverb:start
```

Open **http://localhost:8000** in your browser.

---

## 8. Useful Day-to-Day Commands

```powershell
# Stop Docker MySQL (from repo root)
docker compose stop mysql

# Start Docker MySQL again later
docker compose up -d mysql

# Open a MySQL shell inside the Docker container
docker compose exec mysql mysql -u puptas_user -psecret puptas

# Run backend & frontend tests (from puptas/)
php artisan test
npm test
```

---

## Troubleshooting

- **`SQLSTATE[HY000] [2002] Connection refused`**: Docker Desktop isn't running or the `mysql` container is still initializing. Run `docker compose ps` and wait until `mysql` shows `healthy`.
- **`storage:link` permission error**: Enable Windows **Developer Mode** or run PowerShell as Administrator and re-run `php artisan storage:link`.
- **Composer complains about `ext-gd` or `ext-zip`**: Open `php.ini` (`php --ini`), uncomment `extension=gd` and `extension=zip`, then restart your terminal.
