# Serein Dining | Smart Food Reservation Assistant for Shahid Beheshti University

**Serein Dining** is a web-based tool designed to manage and automate students' meal reservations at **Samad**, Shahid Beheshti University's food service platform. Its goal is to simplify the weekly process of checking the meal schedule, selecting preferred meals, and submitting reservations—without requiring users to repeat every step manually.

> Serein Dining is an independent tool that works alongside Samad. It uses Samad's services to perform reservation operations and is not an official replacement for the university's platform.

---

## Features

- **Samad account integration:** User credentials are validated against Samad during registration.
- **Automatic weekly reservations:** Once the weekly meal schedule is detected, eligible users' reservations are added to the processing queue.
- **Manual reservation:** Users can request an immediate reservation run for the current week from their dashboard.
- **Meal prioritization:** Users can rank their preferred meals so the reservation process can take their preferences into account.
- **Reservation day selection:** Each user can enable or disable reservation days from Saturday through Wednesday. This setting applies to both automatic and manual reservation runs.
- **Status reporting:** Reservation results and daily statuses can be viewed from the dashboard.
- **Subscription management:** Automatic reservation processing depends on the user's subscription being active.
- **Processing queue:** User reservation requests are processed through a queue, making background tasks easier to manage.
- **User administration:** The project includes an administration area for viewing and monitoring user and reservation-task status.

## Technology Stack

- PHP
- MySQL / MariaDB
- HTML, CSS, and JavaScript
- HTTP communication with Samad APIs using cURL
- Scheduled execution through Cron on hosting environments such as cPanel

## Project Structure

```text
project/
├── foodapp/
│   ├── config.php          # Private configuration and database connection
│   ├── bootstrap.php       # Initialization, sessions, database, shared functions
│   ├── dining.php          # Communication with Samad services
│   ├── reserver.php        # Reservation logic and processing queue
│   ├── cron.php            # Scheduled-task entry point
│   ├── payment.php         # Payment/credit-transfer related logic
│   └── logs/               # Application logs (created at runtime)
├── public_html/
│   ├── index.php
│   ├── login.php
│   ├── register.php
│   ├── dashboard.php
│   ├── admin.php
│   ├── setting.php
│   ├── subscription.php
│   └── logout.php
└── database/
    └── migrations/
        └── 20261118_user_reservation_days.sql
```

Deployment files, web-server configuration, static assets, or database initialization scripts may be maintained separately depending on the version being deployed.

---

## Requirements

The hosting environment should provide:

- A PHP version compatible with the project code
- MySQL or MariaDB
- Required PHP extensions, including `PDO`, `pdo_mysql`, `curl`, `openssl`, and `mbstring`
- Outbound HTTPS access from the server to `dining.sbu.ac.ir`
- Permission to configure Cron jobs
- A domain name and valid SSL certificate for the user panel

Verify the exact PHP version and configuration against your hosting environment and deployed project version.

## Installation and Setup

### 1. Prepare the Files

- Place the contents of `public_html` in your website's document root.
- Keep the `foodapp` directory outside the public web root. The current file layout assumes that this directory can be reached using `dirname(__DIR__)`.
- Create `foodapp/config.php` for your environment. The real configuration file is not included in the source package and must be completed with your server and database credentials.

### 2. Configure Secrets

The `foodapp/config.php` file must provide the configuration values required by the application. The keys used by the code include:

- `db_host`, `db_name`, `db_user`, `db_pass`
- `enc_key`
- `timezone`
- `debug_mode`
- `sub_days`
- `trial_offset_days`
- `payment_mode`

`enc_key` must be a secure random 32-byte key stored in Base64 format. It is used to encrypt sensitive Samad account information. Keep it private, do not commit it to a public repository, and do not change it after user credentials have been stored unless you have a proper key-migration plan. Changing the key may make previously encrypted credentials unreadable.

### 3. Prepare the Database

The project requires its core database tables for users, meals, user preferences, subscriptions/payments, request limits, and the reservation queue. The complete database schema must be created according to the original deployed version of the project.

The following migration is also required for the reservation-day selection feature:

```text
database/migrations/20261118_user_reservation_days.sql
```

This migration creates the `user_reservation_days` table and enables all five days (Saturday through Wednesday) for existing users who do not already have saved day preferences. Re-running the migration should not reset users' existing selections.

### 4. Configure Cron

The `foodapp/cron.php` file should be executed through Cron using PHP CLI. Example (replace the paths with the correct paths for your hosting environment):

```cron
* * * * * /usr/local/bin/php /home/USERNAME/foodapp/cron.php >/dev/null 2>&1
```

Make sure the PHP CLI binary path and script path are correct. This script is designed to run through CLI; direct web access to it is not permitted.

### 5. Initial Verification

After installation:

1. Test login and registration in a staging environment.
2. Verify that a test account can connect to Samad.
3. Configure meal priorities and permitted reservation days.
4. Test manual reservation with a test account and suitable test conditions.
5. Review logs and reservation results.
6. Enable Cron after the previous checks have passed.

---

## Reservation Day Selection

The current selectable days are:

| Internal value | Day |
|---:|---|
| 0 | Saturday |
| 1 | Sunday |
| 2 | Monday |
| 3 | Tuesday |
| 4 | Wednesday |

Each user must select at least one day. Reservations are not submitted for days that the user has not selected. This setting is checked in both automatic and manual reservation flows.

## Security and Operational Notes

- Samad passwords and related tokens are stored using the encryption mechanism implemented in the code. The security of the `enc_key` is therefore critical.
- Use HTTPS across the entire user panel.
- Do not expose `config.php`, application logs, or database backups through the public web root.
- Back up both application files and the database before every update.
- Test changes in a staging environment with a test account before deploying them to production.
- Restrict Cron access and store diagnostic output in secure logs.
- Changes to Samad's API or platform policies may require updates to the integration code.
- Successful reservations depend on meal schedule availability, valid account credentials and tokens, Samad's reservation rules, and sufficient balance in the user's Samad account.
- Serein Dining cannot guarantee that Samad will accept a reservation. Always verify the final result in the reservation report and, when necessary, in Samad itself.

## Limitations and Transparency

This repository does not necessarily include deployment secrets, real credentials, the actual configuration file, or every database initialization script. Before deployment, verify the database schema and configuration required by the version you are using. Never publish passwords, access tokens, or encryption keys in the README, public source code, or issue reports.

## Contributing and Bug Reports

When reporting a problem, provide the following information where possible, without exposing sensitive data:

- PHP version and database type
- The step at which the issue occurred
- An error message with personal and secret information removed
- General meal-schedule status and approximate time of the incident
- Expected behavior and actual behavior

**Never** include your Samad password, student number, access token, session cookie, or `config.php` file in a bug report.

---

## Disclaimer

Serein Dining is an independent, unofficial software project intended to simplify student meal reservations. It is not affiliated with Shahid Beheshti University or the official developers of the Samad platform unless explicitly stated otherwise. Use of this project must comply with university regulations and Samad's terms and policies.
