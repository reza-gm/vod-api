# Deploying to Ubuntu with Apache

Needs Ubuntu 22.04 or newer (PHP 8.1+). Replace `USER` and `SERVER_IP` with your own.

The site runs on port 9095 because the TV app calls `http://SERVER_IP:9095/api.php`.
To use another address, change `vodApiBaseUrl` in the TV app and rebuild it.

| Path in `/var/www/vod-api` | What it is | In git |
|---|---|---|
| `public/` | The only folder Apache serves | yes |
| `public/images/` | Posters and backgrounds, downloaded or uploaded | no |
| `data/library.sqlite` | The database, created on the first request | no |
| `secret.php` | API key and admin password | no |
| `config.php` | Other settings | yes |

## First install

### 1. Install Apache, PHP and the extensions

```bash
sudo apt update
sudo apt install -y apache2 libapache2-mod-php git
```

A server can have several PHP versions, so install the extensions for the one Apache uses:

```bash
V=$(ls /etc/apache2/mods-enabled/ | grep -oP 'php\K[0-9]+\.[0-9]+' | head -1); echo "$V"
sudo apt install -y php$V-sqlite3 php$V-curl php$V-mbstring php$V-xml
```

### 2. Download the project

```bash
sudo git clone https://github.com/reza-gm/vod-api.git /var/www/vod-api
cd /var/www/vod-api
sudo mkdir -p public/images
```

### 3. Add the secrets

```bash
sudo cp secret.example.php secret.php
sudo nano secret.php
```

Set `openai_api_key` and `admin_password`. With an empty password, anyone can use the admin page.

### 4. Bring an existing library (optional)

The database and the images belong together: copy both from the same place.

From a PC, run this in the project folder:

```bash
scp data/library.sqlite USER@SERVER_IP:/tmp/
scp -r public/images USER@SERVER_IP:/tmp/vod-images
```

Then on the server:

```bash
sudo mv /tmp/library.sqlite data/
sudo cp /tmp/vod-images/* public/images/
```

From an old version that used JSON, put its `library.json` in `data/` and its images in `public/images/`.
Do it before the first request: the JSON is only imported when the database is created.

### 5. Set permissions

Apache (`www-data`) writes to `data/` and `public/images/`, and only reads `secret.php`:

```bash
sudo chown -R www-data:www-data data public/images
sudo chown root:www-data secret.php
sudo chmod 640 secret.php
```

PHP accepts uploads up to 2 MB by default. To upload bigger images on the admin page:

```bash
printf 'upload_max_filesize = 10M\npost_max_size = 12M\n' | sudo tee /etc/php/$V/apache2/conf.d/90-vod-api.ini
```

`$V` comes from step 1. This applies to every site on the server, and takes effect when Apache restarts (step 6).

### 6. Create the Apache site

Check whether Apache already listens on the port, or another site uses it:

```bash
sudo grep -rn "9095" /etc/apache2/ports.conf /etc/apache2/sites-enabled/ /etc/apache2/conf-enabled/
```

- No `Listen 9095` line: add one to `/etc/apache2/ports.conf`. It must exist only once.
- Another site has `<VirtualHost *:9095>`: disable it with `sudo a2dissite FILE_NAME`.

Create `/etc/apache2/sites-available/vod-api.conf`:

```apache
<VirtualHost *:9095>
    DocumentRoot /var/www/vod-api/public

    <Directory /var/www/vod-api/public>
        Options -Indexes
        AllowOverride None
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/vod-api-error.log
    CustomLog ${APACHE_LOG_DIR}/vod-api-access.log combined
</VirtualHost>
```

Turn it on. Restart only if `configtest` says `Syntax OK`, or every site on the server goes down:

```bash
sudo a2ensite vod-api
sudo apache2ctl configtest && sudo systemctl restart apache2
```

### 7. Open the port

```bash
sudo ufw allow 9095/tcp
```

Open it in the hosting provider's firewall too, if there is one.

### 8. Test

```bash
curl http://localhost:9095/api.php
```

This should print JSON. `http://SERVER_IP:9095/` should ask for a password: any username, and your `admin_password`.

## Update

Push the changes to GitHub, then on the server:

```bash
sudo git -C /var/www/vod-api pull
```

The secrets, database and images are not in git, so this leaves them alone.

## Back up

Run it while no scan is in progress. `secret.php` is not included, so keep a copy of it somewhere safe.

```bash
sudo tar czf ~/vod-backup-$(date +%F).tar.gz -C /var/www/vod-api data public/images
```

To restore, extract it and repeat step 5:

```bash
sudo tar xzf ~/vod-backup-DATE.tar.gz -C /var/www/vod-api
```

## Troubleshooting

A 500 error means PHP crashed. The reason is in the log:

```bash
sudo tail -n 20 /var/log/apache2/vod-api-error.log
```

| Problem | Fix |
|---|---|
| `Cannot define multiple Listeners on the same IP:port` | `Listen 9095` is there twice. Keep one (step 6). |
| `could not find driver` | The SQLite extension is missing for Apache's PHP version. Repeat the second part of step 1, then `sudo systemctl restart apache2`. |
| `Failed opening required ... secret.php` | The file is missing or Apache can't read it. Steps 3 and 5. |
| `unable to open database file`, `readonly database` | Step 5. |
| `syntax error ... secret.php` | Each value needs quotes around it and a comma after it. |
| Images give 404 | They must be directly in `public/images/`, not in a folder inside it, and match the names in the database. |

If the images are lost, download them again (images you set by hand only come back from a backup). "Fetch missing images" skips titles the database already has images for,
so clear those records first (this doesn't touch the movies or series), then click it on the admin page:

```bash
sudo apt install -y sqlite3
sudo -u www-data sqlite3 /var/www/vod-api/data/library.sqlite "DELETE FROM artwork;"
```

## Security

The site uses plain HTTP, so the admin password is not encrypted on the way. Use one you don't use anywhere else.
