# Installation guide: VentureX ERP and CRM

This is the shortest path to a working install for a new company. Use **Clean Production Mode**. Do not use Demo Preview Mode on a server that other people can reach.

The release ZIP already contains PHP dependencies and compiled CSS/JS. You do **not** need Composer or npm for this package.

## Option A: Windows 10/11 with Docker Desktop, easiest for most SMEs

1. Install **Docker Desktop** and start it. Leave the default settings.
2. Put the ZIP in a folder such as `C:\VentureX`.
3. Open **PowerShell** and run these commands one at a time:

   ```powershell
   cd C:\VentureX
   Expand-Archive -LiteralPath .\VentureX-ERP-CRM-Appsumo-Release-v2.7-HARDENED.zip -DestinationPath . -Force
   cd .\VentureX-ERP-CRM
   Copy-Item -LiteralPath .env.example -Destination .env -Force
   notepad .env
   ```

4. In Notepad, change only these lines first. Use your own long database password:

   ```ini
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=http://localhost
   DB_CONNECTION=mysql
   DB_HOST=mysql
   DB_PORT=3306
   DB_DATABASE=venturex
   DB_USERNAME=venturex
   DB_PASSWORD="choose-a-long-unique-password"
   ```

   Save and close Notepad. Never share this `.env` file.

5. Back in PowerShell, run:

   ```powershell
   docker compose -f docker/docker-compose.yml --project-directory . up -d --build
   docker compose -f docker/docker-compose.yml --project-directory . exec app php artisan key:generate
   ```

6. Open your browser and go to `http://localhost/install`.
7. Choose **Clean Production Mode**.
8. Enter your **company name**, **default currency**, **industry**, and your own admin name, email, and password. The company name is used exactly as you type it. It is never copied from your personal name.
9. Finish the wizard. If the last screen says installation complete, click the login link and sign in with the admin email and password you created.

To stop the app later, run `docker compose -f docker/docker-compose.yml --project-directory . down`. To start it again, run the same command with `up -d` instead of `down`.

## Option B: Linux VPS with Nginx, best for enterprises

Use this when your company has an IT team or a dedicated server.

1. Install PHP 8.4, MySQL 8, and Nginx. Set the site document root to the package's `public/` directory, not the project root.
2. Create an empty database and a dedicated database user:

   ```sql
   CREATE DATABASE venturex_erp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'venturex_user'@'localhost' IDENTIFIED BY 'choose-a-long-unique-password';
   GRANT ALL PRIVILEGES ON venturex_erp.* TO 'venturex_user'@'localhost';
   FLUSH PRIVILEGES;
   ```

3. Upload the ZIP to `/var/www/venturex` and unzip it there.
4. Copy the environment file and generate the key:

   ```bash
   cd /var/www/venturex
   cp .env.example .env
   php artisan key:generate
   ```

5. Edit `.env` and set only these required values first:

   ```ini
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://erp.example.com
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_DATABASE=venturex_erp
   DB_USERNAME=venturex_user
   DB_PASSWORD="choose-a-long-unique-password"
   ```

6. Allow the web server to write only the folders that need writes:

   ```bash
   sudo chown -R www-data:www-data storage bootstrap/cache
   sudo find storage bootstrap/cache -type d -exec chmod 775 {} +
   sudo find storage bootstrap/cache -type f -exec chmod 664 {} +
   ```

7. Enable HTTPS with a real certificate, then open `https://erp.example.com/install`.
8. Choose **Clean Production Mode**, enter the company details including industry, create the first admin, and finish.

After install, the installer locks itself. If a page shows a configuration error, run `php artisan config:clear` and reload.

## First 30 minutes after install

1. Sign in with the admin account you created. No demo accounts are created in Clean Production Mode.
2. Open **Admin → Settings → Company** and confirm the company name, currency, tax ID, logo, and industry.
3. Open **Admin → Users** and add your team. Give each person the least role they need. Add MFA for administrators.
4. Open **Admin → Settings → Plan & Layers**. Paste your AppSumo code there if you have one. No card field is used for AppSumo redemption. A second code can be pasted in the same place to reach the two-code tier.
5. Add your own records in this order: units and tax rates, chart of accounts, products, customers, suppliers, then sales and purchase documents.
6. Set up backups for the database and `storage/` folder before real data goes in.

## Simple industry starting map

The installer stores your industry. It does not create fake sample data in production. Use this map to decide which modules to set up first.

| Your industry | Set up first | Then add |
|---|---|---|
| Manufacturing and trading | Products, suppliers, purchase orders, inventory, stock movements | Landed costs, sales orders, invoices |
| Retail and distribution | Products, warehouses, stock movements, customers | Sales orders, payments, receivables |
| Services and agencies | Customers, leads, opportunities, activities | Quotations, invoices, payments |
| Import and export | Suppliers, containers, shipments, landed costs | Purchase orders, products, finance |
| General SME or office | Customers, products, chart of accounts | Invoices, expenses, HR basics |

Industry template upgrade packs are not provisioned by this release. Do not buy or promise them as working features yet.

## Common first-run checks

- **Install page loops or says already installed:** remove `storage/.installed` only if you intentionally want to reinstall an empty database. Never do this on a live company database.
- **Blank page or missing styles:** confirm the document root points to `public/` and that `public/build/manifest.json` exists. Do not run `npm install` for this bundled release.
- **Database error:** recheck the DB values in `.env`, then run `php artisan config:clear`.
- **HTTPS links broken:** set `APP_URL` to the exact `https://` address buyers use.
- **Forgot the admin password:** use the password reset flow on the login page, or ask the server owner to reset it with `php artisan` outside business hours.

## Keep it safe

- Keep `.env` private. Never share it or paste it into chat.
- Do not commit `.env`, database dumps, private keys, or `storage/.installed`.
- Use HTTPS, unique passwords, and TOTP MFA for administrators.
- Back up the database and `storage/` daily and test a restore before going live.
