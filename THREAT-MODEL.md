# Threat model: CHIP for Fluent Forms
<!-- threat-model-format: 1 -->

## System
WordPress plugin that registers CHIP as a Fluent Forms Pro payment method. A payer submits a Fluent Forms form, the plugin creates a CHIP purchase and redirects the payer to CHIP; CHIP returns the payer by redirect and calls the plugin's public IPN endpoint; signed CHIP refund webhooks update the Fluent Forms transaction. The plugin runs inside a WordPress site exposed to the internet (assumed), usually as a single-site install (assumed), and stores merchant credentials in WordPress options. It ships the plugin PHP and settings assets; tests, scripts, and GitHub workflows do not ship. Public rate limiting keys on the client IP: the `ff_chip_client_ip` filter, then CF-Connecting-IP when REMOTE_ADDR is a Cloudflare edge range, then a public REMOTE_ADDR. X-Forwarded-For is trusted only when the proxy address is listed through the `ff_chip_trusted_proxy_ips` filter; sites behind any other proxy/CDN must set `ff_chip_client_ip` or trust the proxy address. If no real client IP is available, a higher site-wide ceiling applies instead of disabling rate limiting (one client can still exhaust that shared ceiling) (assumed). Release and prepare-release workflows execute the workflow definition from the triggering ref, so repository tag protection and a required-reviewer `wordpress-org` environment for deploy (plus protected environment secrets or restricted write access for prepare-release) are required owner settings to keep unreviewed workflow definitions away from SVN and other release secrets (assumed).

## Principals
- P1 unauthenticated internet user / payer: submits public Fluent Forms forms and can send arbitrary requests to public WordPress endpoints. Controls form answers, query arguments on the payment return and IPN endpoints, and request headers/body. Trusted for: nothing by default.
- P2 logged-in WordPress user without `manage_options` (for example a subscriber or Fluent Forms entry viewer): controls their own form submissions and can attempt the public payment/return endpoints. Trusted for: nothing administrative.
- P3 WordPress administrator with `manage_options` (assumed): configures CHIP credentials, per-form overrides, payment methods, refund synchronization, and backup/export. Trusted for: changing plugin settings and viewing exported settings.
- P4 CHIP payment gateway: the external payment provider that returns redirects, polls/status responses, and sends signed refund webhooks. Controls the CHIP API responses used for payment status and the webhook payload; trusted only after the plugin's signature/status checks pass.
- P5 installed Fluent Forms / Fluent Forms Pro code: trusted dependency that owns form submission, payment transaction, and notification hooks. Controls submission records, form settings, and hook arguments passed into this plugin.
- P6 WordPress database and options storage: trusted persistence for submissions, transactions, plugin settings, and webhook public keys.
- P7 repository collaborator with write access: can push branches and tags, create releases, and dispatch workflows. Trusted for: reviewed changes merged to the default branch; not for publishing unreviewed commits.

## Assets
- A1 CHIP merchant secret key and brand ID (global and per-form): access to create purchases, read payments, and issue refunds on the merchant's CHIP account.
- A2 Payment integrity: the link between a form submission, its configured amount/currency, and a paid CHIP purchase; a false paid state can trigger form actions, notifications, or downstream fulfilment.
- A3 Payer and transaction data: form responses, payer email/name, transaction notes, CHIP purchase/refund payloads, and Fluent Forms payment logs.
- A4 Site and CHIP API availability: WordPress request workers and the merchant's CHIP API rate/quota.
- A5 Refund webhook integrity: the public keys and per-form routing that decide whether a refund webhook is accepted.

## Wanted
- W1 An unauthenticated actor makes an unpaid or failed submission appear paid, or causes paid-side actions/notifications to run, by abusing the public return or IPN endpoint (assumed).
- W2 A purchase or refund is accepted for the wrong amount, wrong currency, wrong transaction, or wrong form/credential pair (assumed).
- W3 A request with invalid or missing authorization changes plugin settings, exports credentials, imports backup data, or registers webhooks (assumed).
- W4 A refund webhook is accepted without a valid signature, with the wrong per-form public key, or changes the wrong transaction (assumed).
- W5 Payer-controlled form input reaches CHIP purchase fields, admin settings, logs, or HTML in a way that crosses a trust boundary (assumed).
- W6 An unauthenticated request causes unbounded CHIP API calls, database lock hold, or other resource exhaustion (assumed).
- W7 Payment-method whitelist configuration is bypassed or silently widened to unavailable/disallowed methods (assumed).

## Not wanted
- (assumed) Live production payment testing, real CHIP/SMS delivery, and destructive deployment changes are outside this assessment.

## Validation
- V1 A finding names the request, the principal that sends it, the handler path to the state change, and the concrete observable result.
- V2 A finding traces the source path and the missing control in this repository; deployment or Fluent Forms core facts that the repository does not show are marked as needing validation.
- V3 No finding relies on live payment endpoints, production credentials, or modifying a live site; bounded local/source evidence is enough.

## Surfaces
### S1 Checkout purchase creation and return
- paths: `includes/class-chip-fluent-forms-purchase.php`
- reached by: P1, P2, P5
- input: Fluent Forms submission data, form settings, query arguments on the return URL, and CHIP status responses.
- invariants:
  - I1 The purchase amount and currency are derived from the Fluent Forms submission, and unsupported currencies stop before a purchase is created. Enforced: `includes/class-chip-fluent-forms-purchase.php` `handlePaymentAction` / `is_form_currency_supported`.
  - I2 Return processing only applies a CHIP status to the transaction that matches both the submission and the supplied transaction hash / stored charge ID. Enforced: `includes/class-chip-fluent-forms-purchase.php` `redirect`.
  - I3 Paid-side submission/notification actions run at most once for a paid submission. Enforced: `includes/class-chip-fluent-forms-purchase.php` `handlePaid`.
  - I4 Only a CHIP response whose status is `paid` changes a transaction to paid. Enforced: `includes/class-chip-fluent-forms-purchase.php` `redirect`, `success_callback`.
  - I16 A configured payment-method whitelist is never silently dropped: when none of the configured group members is available for the amount, the resolver keeps the configured/expanded whitelist instead of returning an empty list that the caller would omit, so checkout cannot widen to every method. Enforced: `includes/class-chip-fluent-forms-purchase.php` `resolve_duitnow_methods`, `create_purchase`.

### S2 CHIP IPN and refund webhook
- paths: `includes/class-chip-fluent-forms-purchase.php`, `includes/admin/class-chip-fluent-forms-webhook-setup.php`
- reached by: P1, P4
- input: public endpoint query arguments (`payment_method`, `submission_id`), raw JSON webhook body, and the `X-Signature` header.
- invariants:
  - I5 Success callbacks re-query CHIP using the submission's stored purchase ID and require the transaction to match that charge ID. Enforced: `includes/class-chip-fluent-forms-purchase.php` `success_callback`.
  - I6 A refund webhook changes transaction state only after RSA signature verification with the configured public key for that form. Enforced: `includes/class-chip-fluent-forms-purchase.php` `refund_callback`.
  - I7 Only a `payment.refunded` webhook for the matching charge ID with a successful refund payload is recorded. Enforced: `includes/class-chip-fluent-forms-purchase.php` `refund_callback`.
  - I8 Webhook registration and public-key storage use the credentials and form scope that were saved. Enforced: `includes/admin/class-chip-fluent-forms-webhook-setup.php` `global_public_key`, `form_public_key`.

### S3 Admin settings, backup, and export
- paths: `includes/class-chip-ff-settings-page.php`, `includes/class-chip-ff-settings.php`, `includes/admin/global-settings.php`, `includes/admin/form-settings.php`, `includes/admin/backup-settings.php`
- reached by: P3
- input: WordPress admin POST settings, import JSON, reset controls, and the export AJAX request.
- invariants:
  - I9 Settings are written only after a valid options nonce and the configured `menu_capability` are checked. Enforced: `includes/class-chip-ff-settings-page.php` `maybe_save`.
  - I10 Settings export requires a valid backup nonce, the matching option slug, and the configured capability. Enforced: `includes/class-chip-ff-settings-page.php` `export_options`.
  - I11 Submitted settings keep previously stored values when field validation fails. Enforced: `includes/class-chip-ff-settings-page.php` `sanitize_and_validate`.

### S4 CHIP API client, plugin bootstrap, and release pipeline
- paths: `includes/class-chip-fluent-forms-api.php`, `includes/class-chip-fluent-forms-register.php`, `chip-for-fluent-forms.php`, `includes/chip-ff-functions.php`, `uninstall.php`, `.github/workflows/**`
- reached by: P1, P2, P3, P4, P5, P7
- input: purchase/refund parameters, payment IDs from stored metadata, settings saved by P3, plugin lifecycle hooks, and pushed tags/releases dispatched by P7.
- invariants:
  - I12 A CHIP API client instance is keyed by the credential pair, so a per-form override cannot reuse another form's credentials. Enforced: `includes/class-chip-fluent-forms-api.php` `get_instance`.
  - I13 API requests use the fixed CHIP root URL and carry the secret key only in the Authorization header; TLS verification is enabled unless the explicit filter overrides it. Enforced: `includes/class-chip-fluent-forms-api.php` `request`.
  - I14 The plugin boots only when the Fluent Forms payment classes are available, and uninstall removes the plugin's stored options. Enforced: `chip-for-fluent-forms.php` `load_chip_for_fluent_forms`; `uninstall.php` `ff_chip_uninstall_site`.
  - I15 When the reviewed default-branch workflow definition runs, a deploy (trunk or release) publishes only a commit reachable from the default branch. Tag pushes and `workflow_dispatch` execute the workflow definition from the triggering ref, so repository tag protection and the `wordpress-org` environment's required reviewers are assumed owner settings rather than a code-only guarantee. Enforced: `.github/workflows/deploy.yml` `Verify deploy commit is on the default branch`.
  - I17 Workflow actions are pinned to full commit SHAs, each workflow declares explicit least-privilege permissions, and event/tag/input values enter shell steps through environment variables rather than `${{ }}` interpolation. Enforced: `.github/workflows/*.yml` `env`.

## Global invariants
- G1 Lower-trust principals cannot make a transaction paid without a CHIP response that reports `paid` and matches the stored purchase/charge ID. Enforced: `includes/class-chip-fluent-forms-purchase.php` `redirect`, `success_callback`.
- G2 Merchant credentials and webhook public keys can be changed only by a capability-checked, nonce-checked administrator action. Enforced: `includes/class-chip-ff-settings-page.php` `maybe_save`; `includes/admin/class-chip-fluent-forms-webhook-setup.php` `setup_public_key`.
- G3 Only an explicit CHIP failure status moves a transaction to failed; a paid or refunded transaction is never downgraded. Enforced: `includes/class-chip-fluent-forms-purchase.php` `is_failed_status`, `is_paid_or_refunded_status`.
- G4 Public return/IPN handlers are rate-limited and validate the submission, purchase ID, and transaction before calling CHIP. Enforced: `includes/class-chip-fluent-forms-purchase.php` `allow_public_request`, `redirect`, `success_callback`.
