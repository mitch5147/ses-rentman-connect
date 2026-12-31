# SES Rentman Connect

WordPress plugin that connects a WooCommerce hire shop to [Rentman](https://rentman.io):

- Syncs Rentman equipment marked "In webshop" into WooCommerce products (preview first, never deletes).
- Turns the cart into a hire list: hire dates and venue at checkout, no payment.
- Sends each hire request to Rentman as a project request (test mode by default).
- Updates itself from this repository's releases.

The Rentman API token is never stored in this code or the database. Add it to `wp-config.php`:

```php
define( 'SES_RENTMAN_TOKEN', 'your-token' );
```

Install: download `ses-rentman-connect.zip` from the latest release, then Plugins > Add New > Upload Plugin.
