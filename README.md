# Leto Assistant

Persian shopping assistant for WordPress and WooCommerce. This is a standalone public source snapshot of the plugin based on 1.6.1. The live store configuration, WordPress database, conversations, theme and external workers are excluded.

## Development

Clone into wp-content/plugins/leto-assistant on a staging installation with WooCommerce, PHP 8.2, mbstring, sodium, cURL and DOM. Activate the plugin in WordPress. Use synthetic data for testing. Do not replace a configured live plugin with this snapshot without restoring its settings.

- leto-assistant.php registers the widget, WooCommerce queries and AJAX entry points.
- support.php handles the conversation, staff handoff, message storage and the admin inbox.
- dialogue.php handles context, preference questions and variant follow-ups.
- sizing.php reads measurements and resolves size questions.
- guide.js and guide.css render the customer widget. inbox.js and inbox.css render the staff inbox.
- parcel.php handles Iran Post tracking. A submitted barcode goes to the postal service.
- telegram.php implements the signed support bridge client.

## Integrations

AI and Telegram calls are disabled until configured. The phone link is hidden by default. Set these optional constants in wp-config.php outside this repository. Use your own trusted services and test accounts.

    define('LETO_AI_ENDPOINT', '');
    define('LETO_TELEGRAM_BRIDGE', '');
    define('LETO_SUPPORT_PHONE', '');

The endpoints expect compatible signed JSON handlers, not generic model or Telegram API URLs. The plugin derives its signing key locally from WordPress salts. Never commit salts, bot credentials or customer data. Review data flows before enabling the services.

Catalog suggestions depend on the theme function leto_small_size and the /leto/v1/suggestions REST route. Chart parsing depends on leto_fit_rows. Supply compatible implementations or mocks when developing outside the store.

## Smoke tests

Use a test product with purple in size 35 and cream in size 40. Ask «بنفش سایز ۳۵ دارید؟», then «۴۰ چی؟», then «کرم چی؟». Check that color and size stay paired. Switch products and check that the choice resets. Also check that «قرمز» stays visible but «رمز ورود» is redacted. Test handoff with two separate sessions and a mock bridge.
