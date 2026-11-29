# Choosery seller engagement email reminders

This feature sends optional, honest store-activity reminders to sellers who explicitly enable them in their seller dashboard.

## What it sends

- Monday: a store and product-listing check-in.
- Wednesday: a reminder to share the real store link.
- Friday: a reminder to invite another seller using the seller's referral link.

A seller must have an active account, a store, at least one product listing, and must have enabled reminder emails. The schedule is capped at three emails per week. The messages do not claim that visitors viewed a store; no visitor activity is invented or implied.

## Deployment steps

1. Apply `database/migrations/008_seller_engagement_emails.sql` to the existing production database before merging/deploying the code. This prevents the live seller dashboard from querying a column that has not been created. Fresh installs using `database/init.sql` already include the new schema.
2. Configure the existing Brevo email integration in `config/email.local.php` with a valid API key, verified sender email, and the canonical app URL.
3. Copy `config/cron.local.example.php` to `config/cron.local.php` and set a long random `cron_secret`. Keep the real file out of Git.
4. Configure an external scheduler to send a daily HTTPS GET request to `/cron/seller-engagement.php`, with the HTTP header `Authorization: Bearer YOUR_CRON_SECRET`. The endpoint sends only on Monday, Wednesday and Friday in the Africa/Lagos timezone.
5. Confirm the endpoint returns JSON with `ok: true`. A day outside the schedule returns `No reminder scheduled today.`
6. Log in as a seller, enable **Store reminder emails**, and verify delivery on the next scheduled day. Use the unsubscribe link to test opt-out.

## Hosting notes

The application host does not need to run a local cron daemon; the daily scheduler calls the protected endpoint remotely. Use a scheduler that supports custom HTTP headers and HTTPS. Do not put the secret in a public repository or expose it in a shared screenshot. Email delivery requires PHP cURL and a correctly configured Brevo sender.

## Safety and privacy

- Reminder emails are opt-in; the database migration defaults the setting to disabled.
- Every email contains an unsubscribe link.
- The endpoint authenticates every scheduled run with a secret bearer token.
- A unique user/date log prevents duplicate sends on repeated scheduler calls. Failed sends can be retried by another call that same day.
- Messages describe store setup, product listings, sharing and referrals only. They never fabricate customer visits, orders or sales.
