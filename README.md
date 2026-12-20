# Serein Dining \| Smart Food Reservation Assistant for Shahid Beheshti University

**Serein Dining** is a web-based tool designed by Serein (Sahand Sabet)
to manage and automate students' meal reservations at **Samad**, Shahid
Beheshti University's food service platform. It helps users configure meal
preferences and reservation days, then processes eligible reservations
through scheduled or manual workflows.

> Serein Dining is an independent tool that works alongside Samad. It is
> not an official replacement for, or an official client of, the
> university's platform.

## Repository access and permissions

This repository is published **for viewing and reading only**. Public
visibility does not grant permission to copy, use, run, deploy, modify,
redistribute, sublicense, or incorporate any part of the source code
into another project.

All rights are reserved by the copyright holder. No license is granted
except the limited permission to view the publicly available repository
through the hosting platform's ordinary interface. Any other use
requires prior, explicit, written permission from the copyright holder.

See [LICENSE](LICENSE) for the full terms. Do not assume that a public
repository is open source or that its contents may be reused.

------------------------------------------------------------------------

## Features

-   **Samad account integration:** User credentials are validated
    against Samad during registration.
-   **Automatic weekly reservations:** Once the weekly meal schedule is
    detected, eligible users' reservations are added to the processing
    queue.
-   **Manual reservation:** Users can request an immediate reservation
    run for the current week from their dashboard.
-   **Meal prioritization:** Users can rank their preferred meals so the
    reservation process can take their preferences into account.
-   **Reservation day selection:** Each user can enable or disable
    reservation days from Saturday through Wednesday. This setting
    applies to both automatic and manual reservation runs.
-   **Pizza auto-replacement:** Users can optionally enable automatic
    pizza replacement. The watcher checks each cafeteria (`self_id`)
    independently, using one randomly selected eligible account per
    cafeteria to inspect the shared meal schedule. When pizza becomes
    available, eligible users in that cafeteria are processed
    individually.
-   **One-shot weekly pizza watcher:** After pizza is detected for a
    cafeteria, that cafeteria's users are processed and the watcher is
    marked complete for that cafeteria for the week. It is not watched
    again until the next week.
-   **Pizza replacement rollback:** If the previous meal is removed but
    the pizza reservation fails, the application attempts to restore the
    previous meal. This is best-effort and cannot guarantee restoration
    if Samad rejects the restoration request or is unavailable.
-   **Token refresh:** When Samad reports an expired token, the
    integration can obtain a fresh token and retry the affected
    operation according to the implemented flow.
-   **Status reporting:** Reservation results and daily statuses can be
    viewed from the dashboard.
-   **Subscription management:** Automatic reservation processing
    depends on the user's subscription being active.
-   **Processing queue:** User reservation requests are processed
    through a queue, making background tasks easier to manage.
-   **User administration:** The project includes an administration area
    for viewing and monitoring user and reservation-task status.

### Pizza watcher behavior

The pizza watcher is separate from the primary reservation queue:

1.  It waits until the primary reservation work for the relevant week
    has finished.
2.  It checks each cafeteria independently. During the watching phase,
    one eligible account is selected at random for each cafeteria to
    retrieve that cafeteria's shared meal schedule.
3.  If pizza is not available, no fan-out to the other users is
    performed during that run. The watcher checks again on a later
    scheduled run.
4.  When pizza becomes available for a cafeteria, eligible users who
    enabled the feature in that cafeteria are processed. Each user's own
    reservations are checked because reservation IDs and account
    credentials are user-specific.
5.  Users who already have the pizza reservation, or who do not have a
    qualifying previous lunch reservation, are skipped.
6.  For a replacement, the previous reservation is deleted and the pizza
    reservation is submitted. If the pizza reservation fails after the
    previous reservation was deleted, the application attempts to
    restore the previous meal.
7.  The cafeteria is marked as completed for the week after its user
    batch finishes. It is not watched again until the next week.

The watcher uses the same scheduled Cron entry point as the main
reservation system. Its polling cadence is controlled by the current
implementation in `foodapp/cron.php`. It is not a guarantee that pizza
will be available or that Samad will accept a reservation.

For a user-level failure such as insufficient balance or a reservation
error, the pizza workflow does not keep retrying that user in later Cron
runs once the cafeteria batch has completed. Token-expiration handling
is treated separately by the integration. A restoration attempt is
best-effort: if Samad also rejects the restoration request, the original
meal may remain unreserved.

------------------------------------------------------------------------

## Technology Stack

-   PHP
-   MySQL / MariaDB
-   HTML, CSS, and JavaScript
-   HTTP communication with Samad APIs using cURL
-   Scheduled execution through Cron on hosting environments such as
    cPanel

## Project Structure

``` text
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
├── database/
│   └── migrations/
└── LICENSE
```

Deployment files, web-server configuration, static assets, or database
initialization scripts may be maintained separately depending on the
version being deployed.

------------------------------------------------------------------------

## Requirements

The hosting environment should provide:

-   A PHP version compatible with the project code
-   MySQL or MariaDB
-   Required PHP extensions, including `PDO`, `pdo_mysql`, `curl`,
    `openssl`, and `mbstring`
-   Outbound HTTPS access from the server to `dining.sbu.ac.ir`
-   Permission to configure Cron jobs
-   A domain name and valid SSL certificate for the user panel

Verify the exact PHP version and configuration against your hosting
environment and deployed project version.

## Installation and Setup

> **Permission notice:** This repository is published for reading only.
> The instructions below document the architecture and expected
> deployment requirements; they do not grant permission to install, run,
> deploy, or otherwise use the software. Such activities require prior
> written permission from the copyright holder.

### 1. Prepare the Files

-   The application expects the contents of `public_html` to be placed
    in the website's document root.
-   Keep the `foodapp` directory outside the public web root. The
    current file layout assumes that this directory can be reached using
    `dirname(__DIR__)`.
-   Create `foodapp/config.php` for the environment. The real
    configuration file is not included in the public source package and
    must be completed with server and database credentials by an
    authorized party.

### 2. Configure Secrets

The `foodapp/config.php` file must provide the configuration values
required by the application. The keys used by the code include:

-   `db_host`, `db_name`, `db_user`, `db_pass`
-   `enc_key`
-   `timezone`
-   `debug_mode`
-   `sub_days`
-   `trial_offset_days`
-   `payment_mode`

`enc_key` must be a secure random 32-byte key stored in Base64 format.
It is used to encrypt sensitive Samad account information. Keep it
private, do not publish it, and do not change it after user credentials
have been stored unless there is a proper key-migration plan. Changing
the key may make previously encrypted credentials unreadable.

### 3. Prepare the Database

The project requires its core database tables for users, meals, user
preferences, subscriptions/payments, request limits, reservation queue,
and job state. The complete database schema must be created according to
the authorized deployed version of the project.

Database migrations may be provided under `database/migrations/`. Apply
only the migrations corresponding to the exact application version and
deployment. Back up the database before applying any migration.

The reservation-day selection feature uses the `user_reservation_days`
table. Its migration creates the table and enables all five days
(Saturday through Wednesday) for existing users who do not already have
saved day preferences. Re-running the migration should not reset users'
existing selections.

The pizza watcher stores its per-week completion date separately for
each cafeteria using the project's job-state mechanism. Do not delete or
alter the shared job-state table without understanding its use by the
primary reservation workflow.

### 4. Configure Cron

The `foodapp/cron.php` file is designed to be executed through Cron
using PHP CLI. Example (replace the paths with the correct paths for the
hosting environment):

``` cron
* * * * * /usr/local/bin/php /home/USERNAME/foodapp/cron.php >/dev/null 2>&1
```

The PHP CLI binary path and script path must match the hosting
environment. The script is designed to run through CLI; direct web
access to it is not permitted.

### 5. Initial Verification

For an authorized deployment:

1.  Test login and registration in a staging environment.
2.  Verify that a test account can connect to Samad.
3.  Configure meal priorities and permitted reservation days.
4.  Test manual reservation with a test account and suitable test
    conditions.
5.  Test pizza watching and replacement with controlled test accounts,
    including insufficient balance and failed-reservation cases.
6.  Review logs and reservation results.
7.  Enable Cron only after the previous checks have passed.

------------------------------------------------------------------------

## Reservation Day Selection

The current selectable days are:

    Internal value Day
  ---------------- -----------
                 0 Saturday
                 1 Sunday
                 2 Monday
                 3 Tuesday
                 4 Wednesday

Each user must select at least one day. Reservations are not submitted
for days that the user has not selected. This setting is checked in both
automatic and manual reservation flows.

## Security and Operational Notes

-   Samad passwords and related tokens are stored using the encryption
    mechanism implemented in the code. The security of the `enc_key` is
    critical.
-   Use HTTPS across the entire user panel.
-   Do not expose `config.php`, application logs, or database backups
    through the public web root.
-   Back up both application files and the database before every
    authorized update.
-   Test changes in a staging environment with a test account before any
    production deployment.
-   Restrict Cron access and store diagnostic output in secure logs.
-   Changes to Samad's API or platform policies may require updates to
    the integration code.
-   Successful reservations depend on meal schedule availability, valid
    account credentials and tokens, Samad's reservation rules, and
    sufficient balance in the user's Samad account.
-   Pizza replacement is not atomic across the delete and reserve
    operations. The application attempts to restore the previous meal if
    pizza reservation fails, but restoration is best-effort and may also
    fail.
-   Serein Dining cannot guarantee that Samad will accept a reservation.
    Always verify the final result in the reservation report and, when
    necessary, in Samad itself.

## Limitations and Transparency

This repository does not necessarily include deployment secrets, real
credentials, the actual configuration file, or every database
initialization script. Before any authorized deployment, verify the
database schema and configuration required by the exact version. Never
publish passwords, access tokens, encryption keys, or personal data in
the README, public source code, or issue reports.

The software is provided for viewing only and is not licensed for use.
The copyright holder does not authorize or take responsibility for
third-party operation, deployment, modification, or misuse of the code.
To the maximum extent permitted by applicable law, the software and
repository contents are provided "as is", without warranties of any
kind.

## Contributing and Bug Reports

The repository is not open for contributions that reproduce, modify, or
redistribute its code. You may report a suspected issue through the
repository's issue tracker only if the repository owner has enabled that
facility. Do not include copied source code or sensitive information.

When reporting a problem, provide the following information where
possible, without exposing sensitive data:

-   PHP version and database type
-   The step at which the issue occurred
-   An error message with personal and secret information removed
-   General meal-schedule status and approximate time of the incident
-   Expected behavior and actual behavior

**Never** include your Samad password, student number, access token,
session cookie, or `config.php` file in a report.

------------------------------------------------------------------------

## Disclaimer

Serein Dining is an independent, unofficial software project. It is not
affiliated with Shahid Beheshti University or the official developers of
the Samad platform unless explicitly stated otherwise.

The repository is published solely for reading and inspection. No
permission is granted to use, execute, deploy, copy, modify, distribute,
or create derivative works from the code. Any unauthorized use is
outside the copyright holder's authorization and responsibility. To the
maximum extent permitted by applicable law, the copyright holder
disclaims responsibility for third-party use, misuse, deployment, or
consequences arising from actions taken by others.

## Contact

For questions, bug reports, or permission requests regarding the Serein Dining project, please contact the repository owner through Github or Email.

For any request to copy, modify, reuse, distribute, or otherwise use this source code beyond ordinary viewing, please obtain prior written permission from the copyright holder.

Unauthorized use of this project is not permitted.

-   Email: sahandsabet85@gmail.com
-   Website: https://sahandsabet.ir/
