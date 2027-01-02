# SES Rentman Connect

WordPress plugin that connects a WooCommerce hire shop to [Rentman](https://rentman.io):

- Syncs Rentman equipment marked "In webshop" into WooCommerce products (preview first, never deletes).
- Turns the cart into a hire request: hire dates and venue at checkout, no payment for account holders.
- Asks customers to create an account, with their contact details, before checkout (see below).
- Sends each hire request to Rentman as a project request (test mode by default).
- Updates itself from this repository's releases.

The Rentman API token is never stored in this code. Paste it on WooCommerce > Rentman Connect: it is stored encrypted (using the site's own salts), not autoloaded, and never shown again. Or define it in `wp-config.php`, which then takes priority:

```php
define( 'SES_RENTMAN_TOKEN', 'your-token' );
```

Token permissions needed: Equipment (read), Generic (read), Files (read), Requests (read and write), Financial prices. Following Rentman jobs also needs Projects (read) and Project equipment (read). Invoice numbers on the staff page need Finance documents (read).

Install: download `ses-rentman-connect.zip` from the latest release, then Plugins > Add New > Upload Plugin.

## Shop search and spelling

`includes/class-ses-rc-words.php` holds two lists. `SAME_AS` is what customers type and what our gear is called ("smoke machine" finds fog and haze machines); shop search also matches plurals and category names. `SPELLING` corrects known slips in Rentman's names and descriptions as they are synced. Rentman itself isn't changed, and products set to keep their website text are left alone.

## Item pages and stored pages

`includes/class-ses-rc-shop-pages.php` puts "How hiring works" under each item's button, and tells LiteSpeed Cache to keep pages for a week (8 hours for a page with the contact form, whose security code runs out). A change to an item's price or photo clears all stored pages, because WooCommerce saves those without the event LiteSpeed listens for. Cart, checkout, account and staff pages are never stored (LiteSpeed Cache > Cache > Excludes).

## AI assistants

`includes/class-ses-rc-ai.php` helps ChatGPT, Claude, Google's AI answers and others read the site. It corrects Rank Math's structured data (services instead of articles by "admin", gear hired by the day instead of sold new, no price for items on request) and adds our contact details, services, hire categories and how hiring works to WooCommerce's `/llms.txt`. An item or category without a description gets one for search results from its own name and price.

It also fixes WooCommerce's AI shopping answers (UCP): they search with the customers' words above, say the price is for a day's hire, and leave out items on request, which WooCommerce shows as $0.

Service descriptions come from each page's Excerpt. The phone, email, address, social pages and list of makers are at the top of the file. WooCommerce > Settings > AI tools shows what AI shopping tools still miss.

## Accounts before booking

Switch these on when setting up a site (WooCommerce > Settings > Accounts & Privacy): account creation on the My account page, and customers choosing their own password. Set the checkout block's Company field to optional, otherwise checkout clears the company name given at sign-up, and its Phone field to required.

The account pages (home, details, bookings) get their look from `assets/account.css`. The photo on them is the media library item named `ses-speed-stage-lights`, and the tiles are the PA kits, Battery lights and Party and stage lights categories; anything missing is left out.

Google and Apple sign-in: paste the keys on WooCommerce > Customer sign-in, which also shows the return address each one needs. A button only appears once its keys are saved. No add-on is needed. Apple needs a paid Apple Developer account, and the sending email domain registered there so mail reaches customers who hide their address.

## Paying for a booking: card hold or bank transfer

Guests and customers with an account both pay by card: held at checkout, charged when the job is Confirmed in Rentman. Customers with an account can pick bank transfer instead when the booking comes to the "Bank transfer from" amount or more (WooCommerce > Rentman Connect, $2,000 to start, 0 = cards only). Nothing is held then, and staff email the Rentman invoice once the job is confirmed. Our bank details are only on that invoice, never on the website.

The page after booking (`includes/class-ses-rc-thanks.php`) shows the steps, what happens next for how they booked, and the whole booking in one card. It replaces WooCommerce's `checkout/thankyou.php`.

WooCommerce's own "Direct bank transfer" is switched on and worded by this plugin, so leave its settings alone.

## Pickup or delivery

Checkout asks everyone for pickup or delivery and a preferred time, and for a contact on the day if that's someone else (`includes/class-ses-rc-delivery.php`). The answers go on the order, the page after booking, both emails, the staff page and Rentman's remark.

Delivery gets a price at checkout, as its own line in the total and the card hold, when all of these are true:

- the event address was picked from the suggestions or pinned on the map, in a Sydney CBD postcode or within the Local distance (a straight line from the warehouse)
- we unload at the ground floor or a loading dock
- the gear comes to no more than the set amount for one day, as a rough guide to size, because Rentman has no weight for most gear

Otherwise customers are told delivery costs extra and we'll confirm the price. Prices, distance, postcodes and the gear limit are in WooCommerce > Rentman Connect. The prices there are each way and before GST; customers see both ways with GST.

Staff always add the delivery under Transport in the Rentman project. The website reads the project's total, transport included, and adds GST. If that is more than the card hold, the customer gets a pay link with transport on its own line instead of a charge. A bank transfer has no such stop, so staff are asked to tell those customers the price first.

## Guest booking with a card hold

Install and connect the official WooCommerce Stripe plugin. "Book as a guest" then appears at the sign-up step; it stays hidden while Stripe is off. No Stripe settings need changing: this plugin makes checkout hold the card (never charge it), and offers cards only.

- The total is the day rate times Rentman's factor for the number of hire days, or times the number of days where Rentman has no factor.
- On the order, Confirm charges the card and Decline releases it. A hold lasts about 7 days; the "Request emails to" address gets a reminder 2 days and 1 day before it runs out.
- If there is no usable hold (ran out, total went up, or a "Price on request" item), Confirm emails the guest a link to pay instead.
- For a typed card, the website asks Stripe for the bank's own check (3D Secure); the bank decides whether the buyer needs a code. Cards that don't support it still go through.
- One person (by connection, account or email) gets 6 tries an hour and 15 a day that reach payment, and 10 an hour on pay links (`includes/class-ses-rc-guard.php`). Staff have no limit.
- Cart and checkout totals follow the hire dates for guests and signed-in customers. Gear priced on request shows "Price: On request" instead of $0.00.
- Apple Pay and Google Pay show at checkout and on pay links when the visitor's device has them set up. At checkout they wait until the details and hire dates are filled in. They need the site's address registered in Stripe (the Stripe plugin tries this by itself when an admin opens the dashboard); the live address needs it again at launch.
- With "Follow Rentman jobs" on (off by default), Confirmed in Rentman does the same as Confirm, and Cancelled the same as Decline. Each happens once. If the price doesn't match or the charge fails, nothing is charged and the team is emailed.
- If the job's price changes after the guest has paid, the order shows one button: "Send pay link for the extra" or "Refund the difference". Nothing is charged or refunded until it is pressed. Use that button, not WooCommerce's own Refund, for these changes, because the order total has already dropped.

## Customers' own details

My account > My details lets customers see, change, remove, keep or delete what the website has saved.

- Deleting waits while a booking is open, money is owed, or staff have marked a dispute or police report. Nothing tells the website that gear is back, so staff press "Mark gear back and paid" on the staff page.
- It closes the account and clears contact details, event addresses, notes and the saved Rentman request from their bookings. Name, business, ABN, gear, dates, payments and the agreed hire terms stay, because companies must keep those records for 7 years. Nothing deletes them automatically after that: accounts does it by hand, once the account manager approves.
- Rentman and Stripe keep their own copies. The "Accounts emails to" address in the plugin's settings gets an email to clear the customer in Rentman once their account manager approves. If that email can't be sent, nothing is deleted.
- Guests ask by email, and staff press "Delete this guest's details" on a finished booking.
- "Record ID check" saves only who checked and when. "Mark money received" saves who, when and the booking's total.

## Staff bookings page

`/staff-bookings/` lists website bookings for the team: what needs doing first, then what hires are coming up. Staff confirm, price and change jobs in Rentman; the page adds only what Rentman can't do (pay link, refund of a difference, send again), plus Confirm and Decline for when Rentman can't be used.

- Add people under Users > Add New with the role "Booking staff". They see this page and nothing else in WordPress. Administrators and shop managers can use it too.
- Each booking says "Don't hand over the gear yet" with the reasons, until it is confirmed, paid for and the ID check is recorded. It also goes to the top of the list: unpaid bookings from the day before the hire, a missing ID check on the day.
- The website can't see the bank account, so staff press "Mark money received" for bank transfers. If the booking's total goes up after that, it asks for the rest.
- Every press is written on the booking with the person's name, and asks first, showing the amount.
- Paste the address of any Rentman job under WooCommerce > Rentman Connect > Settings to turn on the page's Rentman buttons.
- Each booking shows its website number, Rentman project number and name, and invoice numbers, read from Rentman at most every 10 minutes. This works with "Follow Rentman jobs" off, once the booking is linked to a project.
- A booking confirmed in Rentman with no finished invoice there shows as "Invoice needed", and clears by itself once the invoice is final. At 8am each day, "Accounts emails to" gets one email listing the ones over a business day old. Website bookings only; it never makes an invoice. Needs "Follow Rentman jobs" on.
- When a booking is cancelled in Rentman after the guest paid, staff type how much goes back. It starts at everything paid, and 0 closes the booking with no refund.

Address suggestions and the map pin at checkout come from Geoapify (`assets/places.js`, key in WooCommerce > Rentman Connect; without a key they are off). The pin goes to Rentman as a Google Maps link in the request's remark. The map is Leaflet 1.9.4, in `assets/leaflet`. GST is a display line only (total / 11): prices already include it and WooCommerce tax stays off.

Customer emails (`includes/class-ses-rc-email.php`) have our logo, colours and company footer, and replace WooCommerce's own email header and footer. Booking emails show a booking summary. Account customers get the same booking emails as guests, with bank transfer wording when they chose that.

## Visitor numbers (Google Analytics, Facebook, Microsoft Clarity)

Paste the measurement ID (G-...) in WooCommerce > Rentman Connect > Google Analytics. Counting only happens on sydneyeventservices.com.au, so the test site never adds to the real numbers; there, `window.sesStats.sent` in the browser console shows what would have been counted.

| Event | When |
| --- | --- |
| `search_no_results` | a search found nothing (Google counts searches itself as `view_search_results`) |
| `view_item`, `add_to_cart`, `view_cart` | gear page, added, cart opened |
| `begin_checkout` | went to book: the sign-in page, or the form if they were already in |
| `sign_up`, `booking_form_guest`, `booking_form_account` | got past the sign-in page |
| `add_shipping_info`, `add_payment_info` | dates and delivery filled in, then the book button accepted |
| `purchase` | booking sent. It may still change or be cancelled, so the value isn't income |
| `generate_lead`, `phone_click`, `email_click` | contact form sent, phone number or email tapped |

No names, emails, phone numbers, addresses or order keys are sent. Google's script can read form fields by itself, so on pages with a form it runs in an empty frame (`assets/stats.html`). Signed-in staff aren't counted, nor is a device that has opened `/?ses-stats=off`. All of this applies to Facebook and Clarity too.

- **Facebook pixel** (number in the same settings): `assets/stats.js` sends page views, searches, and the steps above under Facebook's names (ViewContent, AddToCart, InitiateCheckout, AddPaymentInfo, Purchase, Lead, Contact, CompleteRegistration) as picture requests. Facebook's own script is never loaded, because it can read the page. Nothing is sent for visitors in European time zones.
- **Microsoft Clarity** (project ID in the same settings): films scrolling and taps. It only loads on pages without a form, never at sign-in, checkout or in accounts, and never for anyone signed in.
- **Found us through** (`includes/class-ses-rc-source.php`): staff bookings, booking emails to staff and contact form emails say how the person reached the site, such as "Google search". It comes from WooCommerce's order attribution, which has to stay on.
