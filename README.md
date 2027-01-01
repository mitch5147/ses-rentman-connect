# SES Rentman Connect

WordPress plugin that connects a WooCommerce hire shop to [Rentman](https://rentman.io):

- Syncs Rentman equipment marked "In webshop" into WooCommerce products (preview first, never deletes).
- Turns the cart into a hire list: hire dates and venue at checkout, no payment.
- Asks customers to create an account, with their contact details, before checkout (see below).
- Sends each hire request to Rentman as a project request (test mode by default).
- Updates itself from this repository's releases.

The Rentman API token is never stored in this code. Paste it on WooCommerce > Rentman Connect: it is stored encrypted (using the site's own salts), not autoloaded, and never shown again. Or define it in `wp-config.php`, which then takes priority:

```php
define( 'SES_RENTMAN_TOKEN', 'your-token' );
```

Token permissions needed: Equipment (read), Generic (read), Files (read), Requests (read and write), Financial prices.

Install: download `ses-rentman-connect.zip` from the latest release, then Plugins > Add New > Upload Plugin.

## Accounts before booking

Switch these on when setting up a site (WooCommerce > Settings > Accounts & Privacy): account creation on the My account page, and customers choosing their own password. Set the checkout block's Company field to optional, otherwise checkout clears the company name given at sign-up, and its Phone field to required.

Google and Apple sign-in: paste the keys on WooCommerce > Customer sign-in, which also shows the return address each one needs. A button only appears once its keys are saved. No add-on is needed. Apple needs a paid Apple Developer account, and the sending email domain registered there so mail reaches customers who hide their address.
