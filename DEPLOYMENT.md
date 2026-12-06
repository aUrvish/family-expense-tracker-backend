# Production Deployment & Clean Instance Setup Guide

Step-by-step instructions to set up a **clean, empty production instance** of the **Family Expense Tracker** backend from scratch.

---

## 0. Create a Non-Root Ubuntu User & Firewall (Recommended Security)

Run this once while logged in as `root` so you don't run deployments or expose services as `root`:

```bash
# Create non-root ubuntu user and grant sudo + www-data group access
adduser ubuntu
usermod -aG sudo,www-data ubuntu

# Copy your SSH authorized_keys to the new user
rsync --archive --chown=ubuntu:ubuntu ~/.ssh /home/ubuntu

# Configure UFW firewall (allow SSH + HTTP/HTTPS only)
ufw allow OpenSSH
ufw allow 'Nginx Full'
ufw enable
ufw status
```

Switch to the `ubuntu` user (or reconnect via `ssh ubuntu@your-server-ip`) for all remaining steps:

```bash
su - ubuntu
```

*(Optional hardening: once you confirm SSH login works as `ubuntu`, set `PermitRootLogin no` in `/etc/ssh/sshd_config` and run `sudo systemctl restart ssh`.)*

---

## 1. Server Setup & Package Installation (Ubuntu 26.04 LTS)

Install **PHP 8.5**, required PHP extensions, **Composer**, **MySQL 8**, **Nginx**, **Supervisor**, and **Certbot**:

```bash
# Update system packages
sudo apt update && sudo apt upgrade -y

# Install PHP 8.5 + required extensions (Ubuntu 26.04 includes PHP 8.5 natively)
sudo apt install -y curl unzip git software-properties-common \
  php8.5 php8.5-fpm php8.5-cli php8.5-common php8.5-mysql \
  php8.5-bcmath php8.5-curl php8.5-dom php8.5-intl php8.5-mbstring \
  php8.5-redis php8.5-xml php8.5-zip

# Verify PHP version
php -v

# Install Composer 2.x
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
composer --version

# Install Nginx, MySQL 8, Redis, Supervisor, and Certbot
sudo apt install -y nginx mysql-server redis-server supervisor certbot python3-certbot-nginx

# Enable Redis (listens on 127.0.0.1:6379 by default) and verify
sudo systemctl enable --now redis-server
redis-cli ping
ss -tulpn | grep 6379
```

### Secure & Configure MySQL 8 (Single-Instance, Local-Only)

Run MySQL's security wizard (disable remote root login, remove anonymous users and test database):

```bash
sudo mysql_secure_installation
```

Add a single-instance configuration at `/etc/mysql/mysql.conf.d/99-kapih-single-instance.cnf` so MySQL **only listens on `127.0.0.1`** (blocked from outside traffic) with `utf8mb4` and sensible single-server defaults:

```bash
sudo tee /etc/mysql/mysql.conf.d/99-kapih-single-instance.cnf > /dev/null <<'EOF'
[mysqld]
# Local-only access (no external connections)
bind-address = 127.0.0.1
mysqlx-bind-address = 127.0.0.1
local_infile = 0

# UTF-8 defaults
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci

# Single-instance tuning (adjust innodb_buffer_pool_size to ~50% RAM if needed)
max_connections = 100
innodb_buffer_pool_size = 256M
innodb_flush_log_at_trx_commit = 1
EOF

sudo systemctl restart mysql

# Verify MySQL is listening on 127.0.0.1:3306 only (not 0.0.0.0)
ss -tulpn | grep 3306
```

### Create Database & Local-Only User (MySQL 8)

```bash
sudo mysql -e "
CREATE DATABASE family_expense_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'fet_user'@'127.0.0.1' IDENTIFIED BY 'your_strong_db_password';
GRANT ALL PRIVILEGES ON family_expense_tracker.* TO 'fet_user'@'127.0.0.1';
FLUSH PRIVILEGES;
"
```

---

## 2. Clone Repository & Install Dependencies

```bash
sudo mkdir -p /var/www/kapih-expenses
sudo chown -R ubuntu:www-data /var/www/kapih-expenses
cd /var/www
git clone https://github.com/aUrvish/family-expense-tracker-backend.git kapih-expenses
cd kapih-expenses

composer install --no-dev --optimize-autoloader --no-interaction
```

Set directory permissions so both `ubuntu` and `www-data` (Nginx/PHP-FPM) can write logs, cache, and uploads:

```bash
sudo chown -R ubuntu:www-data /var/www/kapih-expenses
sudo chmod -R 775 storage bootstrap/cache
```

---

## 3. Environment Configuration (`.env`)

Create `.env` from `.env.example` and generate the application key:

```bash
cp .env.example .env
php artisan key:generate --no-interaction
```

Update `.env` with your production values:

```env
APP_NAME="Family Expense Tracker"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.yourdomain.com

# Database
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=family_expense_tracker
DB_USERNAME=your_db_user
DB_PASSWORD=your_strong_db_password

# Queue, Cache & Session (Redis)
QUEUE_CONNECTION=redis
CACHE_STORE=redis
SESSION_DRIVER=redis

REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379

# Mail (required for password reset / notifications)
MAIL_MAILER=smtp
MAIL_HOST=your_smtp_host
MAIL_PORT=587
MAIL_USERNAME=your_smtp_user
MAIL_PASSWORD=your_smtp_password
MAIL_FROM_ADDRESS="noreply@yourdomain.com"
MAIL_FROM_NAME="${APP_NAME}"

# Currency & Exchange Rates
BASE_CURRENCY=USD
EXCHANGERATE_API_KEY=your_optional_exchangerate_api_key

# Logging & Laravel Nightwatch (minimal: exceptions + warning+ logs only)
LOG_CHANNEL=stack
LOG_STACK=single,nightwatch
LOG_LEVEL=warning

NIGHTWATCH_ENABLED=true
NIGHTWATCH_TOKEN=your_nightwatch_environment_token
NIGHTWATCH_REQUEST_SAMPLE_RATE=0.0
NIGHTWATCH_COMMAND_SAMPLE_RATE=0.0
NIGHTWATCH_SCHEDULED_TASK_SAMPLE_RATE=0.0
NIGHTWATCH_EXCEPTION_SAMPLE_RATE=1.0
NIGHTWATCH_LOG_LEVEL=warning
```

---

## 4. Database Migration, Seeding & Initial Exchange Rates

Run migrations and seed the required base data (`CategorySeeder` and `CurrencySeeder`):

```bash
php artisan migrate --force --no-interaction
php artisan db:seed --force --no-interaction
```

Fetch initial exchange rates right away:

```bash
php artisan rates:fetch
```

---

## 5. Create Central SaaS Admin User

Create an administrator in the `admins` table to access the Filament console at `https://api.yourdomain.com/console`:

```bash
php artisan make:filament-user
```

---

## 6. Storage Link & Production Optimization

```bash
php artisan storage:link --no-interaction
php artisan optimize
php artisan filament:optimize
```

---

## 7. Cron & Background Workers

### A. Cron Job (Scheduler)

Add this cron entry (`crontab -e`) to run scheduled commands (`rates:fetch`, `recurring:process`, `sanctum:prune-expired --hours=24` daily):

```cron
* * * * * cd /var/www/kapih-expenses && php artisan schedule:run >> /dev/null 2>&1
```

### B. Supervisor (Queue Worker & Nightwatch Agent)

Create `/etc/supervisor/conf.d/kapih-expenses.conf`:

```ini
[program:kapih-expenses-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/kapih-expenses/artisan queue:work --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/kapih-expenses/storage/logs/worker.log
stopwaitsecs=3600

[program:kapih-expenses-nightwatch]
command=php /var/www/kapih-expenses/artisan nightwatch:agent
autostart=true
autorestart=true
user=www-data
redirect_stderr=true
stdout_logfile=/var/www/kapih-expenses/storage/logs/nightwatch-agent.log
```

Reload Supervisor:

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start all
```

---

## 8. Nginx Virtual Host Example

Point the document root to `/var/www/kapih-expenses/public`:

```nginx
server {
    listen 80;
    server_name api.yourdomain.com;
    root /var/www/kapih-expenses/public;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    index index.php;
    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

Enable HTTPS with Certbot (`certbot --nginx -d api.yourdomain.com`).

---

## 9. Verification Checklist

Run these checks after setup:

```bash
# Confirm scheduled tasks are registered
php artisan schedule:list

# Confirm Supervisor processes (worker + nightwatch) are RUNNING
sudo supervisorctl status

# Confirm health endpoint responds 200
curl -I https://api.yourdomain.com/up
```

---

## 10. Updating an Existing Production Deployment

```bash
cd /var/www/kapih-expenses
git pull origin main
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force --no-interaction
php artisan optimize:clear
php artisan optimize
php artisan filament:optimize
php artisan queue:restart
sudo supervisorctl restart kapih-expenses-nightwatch
```
