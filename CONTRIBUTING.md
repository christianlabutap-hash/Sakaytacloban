# Contributing to SakayTacloban

Thanks for helping with the project. This guide covers getting a fresh clone running
locally. For what the system does and how it is organised, see `README.md`.

## Prerequisites

- **PHP 8.2 or newer** with the `pdo_sqlite`, `mbstring`, `openssl`, `fileinfo` and `curl`
  extensions enabled.
- **Composer 2** — <https://getcomposer.org/download/>.
- **Node.js is not required.** The CSS and JavaScript are served directly from `public/`;
  the Vite files are unused skeleton leftovers.

`vendor/`, `.env` and `database/database.sqlite` are not committed, so every fresh clone
has to install and initialise them once.

## First-time setup

From the project root:

```bash
composer install
cp .env.example .env        # Windows PowerShell: Copy-Item .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

Or run `composer setup`, which does everything except start the server.

`php artisan serve` prints the address it is listening on (usually
<http://127.0.0.1:8000>). The TOMECO dashboard is at `/admin/login`; the starter accounts
and their passwords are listed in section 4 of `README.md`. Change them before any real
use.

## Every later run

```bash
php artisan serve
```

After pulling changes, rerun `composer install` and `php artisan migrate --seed` if
dependencies or migrations changed.

## Running the tests

```bash
php artisan test
```

Tests use an in-memory SQLite database and a temporary copy of `data/`, so they do not
modify the real records.

## Troubleshooting

| Message | Fix |
| --- | --- |
| `Failed opening required .../vendor/autoload.php` | `composer install` |
| `No application encryption key has been specified` | `php artisan key:generate` |
| `Database file at path ... does not exist` or `no such table: sessions` | `php artisan migrate --seed` |
| `could not find driver` (SQLite) | Enable `pdo_sqlite` in `php.ini` and restart the terminal |
| `'php' is not recognized` / `command not found` | Add PHP to `PATH`, or call the full path to `php` |
| `composer: command not found` | Install Composer 2 and reopen the terminal |

If a page returns a 500, check `storage/logs/laravel.log`; the last error usually names
the missing step.

## Data and sample records

Everything under `data/` is **sample data, not official transportation information**.
Do not present it to commuters as verified. Administrative edits are written to those JSON
files, so avoid committing local changes to `data/` unless they are intentional sample-data
updates.
