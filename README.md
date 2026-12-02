# Blog Maker

Scans websites (via sitemaps and links) and lists their pages, with keyword and time-window filters. Export to Excel or .txt.

## Requirements

| Need | Version | Notes |
|---|---|---|
| XAMPP (Apache + PHP + MySQL/MariaDB) | PHP 8.1+ | Tested on PHP 8.2, MariaDB 10.4 |
| Python | 3.9+ | Must be on PATH as `python` (Windows) or `python3` (Linux/Mac) |
| Python packages | see `requirements.txt` | urllib3, beautifulsoup4, python-dateutil, openpyxl, PyMySQL |
| Internet access | — | The scanner fetches the target sites |

## Setup

1. Copy the application to `C:\xampp\htdocs\blog-maker`. Keep the `database` folder outside `htdocs` for the import in step 4.
2. Install the Python packages:
   ```bash
   pip install -r requirements.txt
   ```
3. Start **Apache** and **MySQL** in the XAMPP Control Panel.
4. In phpMyAdmin, import `recent_content_tracker.sql` from the private `database` folder. It creates the `recent_content_tracker` database.
5. If your MySQL user, password or Python path differ, edit `config.php`.
6. Open http://localhost/blog-maker/

The local API requires a localhost connection. Submit changes from the Blog Maker origin shown in your browser.

## Deploy from GitHub

The Dockerfile builds the Apache/PHP web app and Python crawler. Use a host that runs containers, such as Railway.

1. In the hosting project, deploy `mariadb:10.11` as a private service with a persistent volume at `/var/lib/mysql`. On Railway, set its start command to `docker-entrypoint.sh mariadbd --bind-address=::` so it can accept connections over the project's private network.
2. Set `MARIADB_DATABASE=recent_content_tracker` and `MARIADB_USER=blogmaker` on the database service. Generate separate secrets for `MARIADB_PASSWORD` and `MARIADB_ROOT_PASSWORD`.
3. Create the web service from this GitHub repository. Set `DB_HOST` to the database service's private hostname and set `DB_NAME`, `DB_USER`, and `DB_PASS` from the matching MariaDB variables. The web service initializes the schema on startup and preserves existing rows.
4. Generate an HTTPS domain and set `APP_ORIGIN` to the full HTTPS origin without a trailing slash, or use Railway's `RAILWAY_PUBLIC_DOMAIN` variable. Set `BLOG_MAKER_PASSWORD` to a unique password of 16 or more characters and no more than 72 bytes. Use the username `blogmaker` to sign in.

For a migration, import your existing MariaDB data privately before starting the app. Keep SQL exports containing rows outside the repository.

AI draft generation also needs an authenticated Codex CLI on the deployment host. Scanning, history, and exports run without that integration.

## Troubleshooting

- **YouTube Search** reads the first page of public keyword results and checks each video's publish date. Time windows use UTC. You can filter the results table and export its visible rows as Excel or text. If YouTube only provides a date or an upload-age label, the table shows that available detail.

- **"Crawler failed to start"**: check `blog-maker-scraper.log` in the server's temporary directory. If Python isn't on PATH, set `PYTHON_BIN` or `python_bin` in `config.php` to the full path of `python.exe`.
- **Excel export fails**: run `pip install openpyxl`.
- **Database connection failed**: MySQL isn't running, or the details in `config.php` are wrong.

## AI blog drafts

Blog Maker generates drafts through the signed-in ChatGPT CLI. Run `codex login` on the Blog Maker server to sign in. Set `BLOG_CODEX_CLI` to the CLI executable path if it cannot be found automatically. The Settings page shows whether the CLI is ready.

The blog queue uses CLI PHP to run its background worker. Set `PHP_CLI_BIN` to the full path of the PHP CLI executable if Blog Maker cannot locate it. Worker startup errors are logged to `blog-maker-blog-worker.log` in the server's temporary directory.

Use **Generate Blog** in scan results or **Regenerate with AI** in a saved draft. Blog Maker reads the public source page and passes its article text and table details to the writing provider. The draft is saved in the local database. A failed regeneration leaves the previous draft available.
