# Notifications

Users see notifications in the app as soon as something needs them. Low stock is checked whenever stock goes down, so the daily job is a safety net.

## Scheduled jobs

```cron
30 7 * * * php /path/to/procurement/cron/check_low_stock.php
35 7 * * * php /path/to/procurement/cron/check_contract_renewals.php
* * * * * php /path/to/procurement/cron/send_emails.php
```

The first also deletes old notifications. The second marks past contracts as expired and warns before others end.

## Email

Email is off by default. In `config/local.php`:

| Setting | Value |
|---|---|
| `MAIL_TRANSPORT` | `mail` to send with PHP's `mail()`, `log` to write to a file for testing, `off` |
| `MAIL_FROM` | Sender address |
| `MAIL_LOG` | File used by `log` |
| `APP_URL` | Site address, used for links in emails |

`mail` needs a working mail server on the host. A failed email is tried five times, then marked `failed` in the `email_queue` table.
