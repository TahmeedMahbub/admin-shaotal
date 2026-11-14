Storefront audit · 14 Nov 2026 · audit only, nothing changed
Shaotal config_data Audit
Every remaining value in the storefront that an admin could reasonably edit, with a proposed config_data key, its format, an example and where it is used today. It adds to the 19 keys already read by App\Support\StoreConfig (shipping, pickup, payments, gift wrap, returns, policy pages, contact details, delivery copy). None of those are repeated here.

22
new keys proposed
41
keys in total with the existing 19
6
problems found on the live site
How values are stored
Everything is JSON, as with the existing 19 keys: text is a quoted string, a group is an object, a list is an array.
Text is plain text. It is HTML-escaped when shown, so no HTML or Markdown. Placeholders such as :year or :deposit are filled in by the storefront.
Images are absolute https URLs, ideally Cloudinary. That matches how the admin already stores hero, category and home images in site_settings, so App\Support\Img can resize them. A storage path won't work: the admin is a separate app with its own filesystem. Logos also need width and height (the page reserves that space, so no layout shift), and the format should be PNG or JPG because emails can't show SVG or WebP.
Links are a site path starting with / or an https:// URL.
null hides an item only where the table says so. Everything else is required.
1. Branding and header
Expected key	Name	Current source / location	Expected format	Example value	Where used · null
header_logo	Header logo	Hardcoded /assets/logos/logo.png, 365×66: partials/header.blade.php:10, :57 (mobile menu); forced again in public/assets/js/data.js:98; BrandedCodeMail::logoUrl(); Seo::organization()	object {url, width, height}, url = https PNG/JPG, width/height positive ints	{"url": "https://res.cloudinary.com/<cloud>/image/upload/shaotal/logo.png", "width": 365, "height": 66}	Desktop header, mobile menu, order and code emails, Organization structured data. Required.
footer_logo	Footer logo	Same file: partials/footer.blade.php:17, app.js:1623 (footer re-render)	object {url, width, height} or null	{"url": "https://res.cloudinary.com/<cloud>/image/upload/shaotal/logo-footer.png", "width": 365, "height": 66}	Footer, desktop and mobile. null hides the logo.
footer_logo_link	Footer logo link	Hardcoded href="/": footer.blade.php:16, app.js:1622	link (path or https URL)	"/"	Footer. Required.
header_nav_extra_links	Extra menu links	"New Arrivals" first and "Bulk Orders" last (categories come from the DB): header.blade.php:18,28, data.js:180,201	object {start: [{label, href}], end: [{label, href}]}	{"start": [{"label": "New Arrivals", "href": "/products?sort=newest"}], "end": [{"label": "Bulk Orders", "href": "/bulk-order"}]}	Desktop menu and mobile menu (both built from NAV_CATEGORIES). [] = none.
search_placeholder	Search box hint	Hardcoded: header.blade.php:70	string	"Search fashion, home decor, jute, handicrafts..."	Search overlay. Required.
seo_default_share_image	Default share image	Hardcoded logo: layouts/store.blade.php:13 (og:image, twitter:image when a page has none)	https URL (1200×630 recommended)	"https://res.cloudinary.com/<cloud>/image/upload/shaotal/share.jpg"	Social previews of every page without its own image. Required.
2. Footer and social links
Expected key	Name	Current source / location	Expected format	Example value	Where used · null
footer_description	Text below the footer logo	Hardcoded twice: footer.blade.php:19, app.js:1625	string or null	"An Australian ecommerce brand offering thoughtfully curated lifestyle pieces — from fashion and handcrafted decor to natural jute items and gifts."	Footer. null hides the paragraph.
social_links	Social media URLs	Already in the DB, in a different table: site_settings rows social_facebook, social_instagram, social_tiktok, read in Storefront::build() (catalog cache, up to ~6 min stale) → BOOT.social → app.js:1627-1629; Seo::organization() sameAs	object {facebook, instagram, tiktok}, each https URL or null	{"facebook": "https://www.facebook.com/shaotal", "instagram": "https://www.instagram.com/shaotal", "tiktok": null}	Footer icons; home page structured data. null hides that icon. YouTube and WhatsApp have no icon or use today, so adding them means new icons in app.js ICONS (a design addition).
footer_shop_column	Footer "Shop" column	Heading and fixed links hardcoded; category links come from the DB: footer.blade.php:7-9, data.js:204-208, app.js:1633	object {heading, links_before: [{label, href}], links_after: [{label, href}]}	{"heading": "Shop", "links_before": [{"label": "All Products", "href": "/products"}, {"label": "New Arrivals", "href": "/products?sort=newest"}], "links_after": [{"label": "Pre-order", "href": "/products?category=preorder"}]}	Footer. Category links are always inserted between the two lists.
footer_link_columns	Other footer columns	"Customer Care" and "About": footer.blade.php:10-11, data.js:209-221, app.js:1637-1642	list of {heading, links: [{label, href}]}	[{"heading": "Customer Care", "links": [{"label": "My Account", "href": "/account"}, {"label": "Contact Us", "href": "/contact"}, {"label": "Shipping", "href": "/shipping"}, {"label": "Payments & Pre-orders", "href": "/payments"}, {"label": "Returns", "href": "/returns"}, {"label": "Request Product Sourcing", "href": "/request"}, {"label": "Bulk & Corporate Orders", "href": "/bulk-order"}]}, {"heading": "About", "links": [{"label": "Terms of Sale", "href": "/terms"}, {"label": "Privacy", "href": "/privacy"}]}]	Footer, in this order. [] = no extra columns.
footer_copyright	Copyright line	Hardcoded: footer.blade.php:31, emails/order-confirmation.blade.php (last line), emails/code.blade.php:42	string; :year and :brand are filled in	"© :year :brand. Curated artisan goods for Australia."	Footer, order confirmation email, verification and reset-code emails. Required.
footer_payment_badges	Payment badges	Hardcoded VISA, Mastercard, AMEX, Apple Pay, Google Pay: footer.blade.php:34-38	list of strings	["Cash on Delivery"]	Footer bottom row. [] hides the row.
3. Home page
Expected key	Name	Current source / location	Expected format	Example value	Where used · null
home_launch_offer	Launch offer strip	Text hardcoded: pages/index.blade.php:48-63; end date hardcoded 2026-10-15T23:59:59+10:00 and expiry message: app.js:3058,3069	object {enabled: bool, badge, title, description, cta_label, cta_link, ends_at: ISO 8601 with offset, expired_message}	{"enabled": false, "badge": "INAUGURAL OFFER · 25% OFF", "title": "Celebrate Our Launch", "description": "Enjoy 25% off selected introductory ranges. Applied automatically at checkout.", "cta_label": "Shop Curated Range →", "cta_link": "#products-section", "ends_at": "2026-10-15T23:59:59+10:00", "expired_message": "Launch offer has concluded. Explore our full permanent collection below."}	Below the hero, desktop and mobile, with a countdown. enabled: false hides the strip.
home_popular_section	"Popular Right Now" heading	Hardcoded: index.blade.php:75-79	object {title, description, link_label, link_url}	{"title": "Popular Right Now", "description": "A selection of pieces we're excited to bring to Australia.", "link_label": "Show All →", "link_url": "/products"}	Home page product slider heading.
home_categories_section	"Shop by Category" heading	Hardcoded: index.blade.php:99-103	object {title, description, link_label, link_url}	{"title": "Shop by Category", "description": "Explore fashion, home & living, natural jute, handcrafted pieces and thoughtful gifts.", "link_label": "View All Products →", "link_url": "/products"}	Home page category cards heading (the cards come from the DB).
home_sourcing_card	Custom sourcing card	Hardcoded: index.blade.php:133-140	object {kicker, title, text, cta_label, cta_link}	{"kicker": "LOOKING FOR SOMETHING UNIQUE?", "title": "Request Custom Sourcing", "text": "Have a custom piece or unlisted item in mind? Tell us what you're looking for and we’ll source it.", "cta_label": "Make a Request", "cta_link": "/request"}	Home page, left card.
home_bulk_card	Bulk orders card	Hardcoded: index.blade.php:147-154	object {kicker, title, text, cta_label, cta_link}	{"kicker": "VOLUME & EVENTS", "title": "Bulk & Corporate Orders", "text": "Planning a wedding, corporate gift set, or retail order? Request special volume pricing & custom variants.", "cta_label": "Request Bulk Order", "cta_link": "/bulk-order"}	Home page, right card.
home_newsletter	Newsletter block	Hardcoded: index.blade.php:170-175	object {kicker, title, text, button_label}	{"kicker": "STAY IN THE LOOP", "title": "Stay in the Loop", "text": "Be the first to know about new arrivals, special offers and upcoming collections.", "button_label": "Join the List"}	Home page, bottom.
4. Labels, checkout copy and page text
Expected key	Name	Current source / location	Expected format	Example value	Where used · null
product_badge_labels	Product badge labels	Hardcoded BADGE_MAP: data.js:109-114. The codes are fixed in Catalog::BADGES and set per product in products.badge.	object {new, launch, lowstock, preorder}, strings	{"new": "NEW", "launch": "LAUNCH OFFER", "lowstock": "LOW STOCK", "preorder": "PRE-ORDER"}	Product cards, product page, search. Codes stay fixed; only the wording is editable.
payment_option_copy	Checkout payment option text	Hardcoded: pages/checkout.blade.php:740-790 (desktop and mobile variants); labels in CashOnDelivery::label() and StripeCard::label()	object {card: {label, title, desc, note, desc_mobile, note_mobile}, cod: {label, title, desc_delivery, desc_pickup, note}}; :deposit and :balance are filled in from the existing deposit key	{"card": {"label": "Credit or Debit Card", "title": "Online Payment", "desc": "Pay just :deposit now to pre-book your order.", "note": "Secure payment via Credit / Debit Card. Remaining :balance payable later.", "desc_mobile": "Pay :deposit now to pre-book.", "note_mobile": "Pay the remaining :balance later by card."}, "cod": {"label": "Cash on Delivery", "title": "Cash on Delivery", "desc_delivery": "Pay the full amount when your order arrives.", "desc_pickup": "Pay the full amount when you collect your order.", "note": "No advance payment required."}}	Checkout step 3; label also shows on order pages and emails, including past orders.
request_response_times	Promised reply times	Hardcoded in success messages: pages/request.blade.php:160 ("within 24–48 hours"), pages/bulk-order.blade.php:277 ("within 24 hours")	object {sourcing, bulk}, strings	{"sourcing": "24–48 hours", "bulk": "24 hours"}	Confirmation after a sourcing or bulk request. This is a service promise, so set it to what the team can actually meet.
page_meta	Page titles and descriptions	Hardcoded @section('title'|'description') in pages/index, products, product-detail, checkout, account, request, bulk-order, verify-email; policy pages in PageController::INFO_PAGES (:314-321)	object keyed by page (home, products, product, checkout, account, request, bulk_order, verify_email, contact, shipping, returns, payments, terms, privacy), each {title, description}	{"home": {"title": "Shaotal - Crafted for YOU", "description": "Discover thoughtfully selected fashion, home decor, natural jute, handcrafted pieces and gifts curated for Australian living."}, "shipping": {"title": "Shipping", "description": "Where Shaotal delivers, shipping costs and how to follow your order."}, "…": "…"}	Browser tab, search results, social previews. On policy pages the title is also the page heading. Product and category pages keep their per-product SEO fields from the DB; products/product are only the fallback text.
5. Problems found during the audit
Launch offer is out of date and its promise isn't implemented.
The countdown ended on 15 Oct 2026, so the home page now shows "Launch offer has concluded". The strip also says "25% off … applied automatically at checkout", but App\Models\Checkout has no automatic discount; only coupons and the online-payment discount exist.
Two footer links go nowhere.
"Our Story" and "Artisan Heritage" point to /#bangladesh-made-section, and no section with that id exists on the home page. They are left out of the example above.
The footer changes after the page loads.
The server-rendered footer has "Payments & Pre-orders"; the JavaScript re-render (data.js FOOTER_LINKS.help) doesn't, so the link disappears once the script runs. One shared key would remove the duplicate.
Payment badges don't match what's offered.
The footer shows VISA, Mastercard, AMEX, Apple Pay and Google Pay. Card payment is off until Stripe is ready, and Apple/Google Pay depend on Stripe settings. That's why the example value is ["Cash on Delivery"].
The brand name is hardcoded in places.
"Shaotal" is written into the header logo's aria-label/alt (header.blade.php:9-10,56-57), into data.js:92-94 defaults, into the product quick-view subtitle "Artisan Crafted · Curated for Australia" (overlays.blade.php:39, a copy of the tagline) and into several meta descriptions. These should read config('storefront.brand') / the tagline. That's a code fix and doesn't need a key.
Home images are loaded but never shown.
site_settings home_living_image, home_jute_image and home_story_image are read into BOOT.homeImages, but no view or script uses them. Don't migrate them; drop the read, or use them once a design section needs them.
6. Complete key list for the Admin team
All 22 new keys with the example values above. Seed every row before the storefront release that reads them; like the existing 19, they will be required.

Copy JSON
{
  "header_logo": {"url": "https://res.cloudinary.com/<cloud>/image/upload/shaotal/logo.png", "width": 365, "height": 66},
  "footer_logo": {"url": "https://res.cloudinary.com/<cloud>/image/upload/shaotal/logo-footer.png", "width": 365, "height": 66},
  "footer_logo_link": "/",
  "header_nav_extra_links": {"start": [{"label": "New Arrivals", "href": "/products?sort=newest"}], "end": [{"label": "Bulk Orders", "href": "/bulk-order"}]},
  "search_placeholder": "Search fashion, home decor, jute, handicrafts...",
  "seo_default_share_image": "https://res.cloudinary.com/<cloud>/image/upload/shaotal/share.jpg",
  "footer_description": "An Australian ecommerce brand offering thoughtfully curated lifestyle pieces — from fashion and handcrafted decor to natural jute items and gifts.",
  "social_links": {"facebook": "https://www.facebook.com/shaotal", "instagram": "https://www.instagram.com/shaotal", "tiktok": null},
  "footer_shop_column": {"heading": "Shop", "links_before": [{"label": "All Products", "href": "/products"}, {"label": "New Arrivals", "href": "/products?sort=newest"}], "links_after": [{"label": "Pre-order", "href": "/products?category=preorder"}]},
  "footer_link_columns": [
    {"heading": "Customer Care", "links": [{"label": "My Account", "href": "/account"}, {"label": "Contact Us", "href": "/contact"}, {"label": "Shipping", "href": "/shipping"}, {"label": "Payments & Pre-orders", "href": "/payments"}, {"label": "Returns", "href": "/returns"}, {"label": "Request Product Sourcing", "href": "/request"}, {"label": "Bulk & Corporate Orders", "href": "/bulk-order"}]},
    {"heading": "About", "links": [{"label": "Terms of Sale", "href": "/terms"}, {"label": "Privacy", "href": "/privacy"}]}
  ],
  "footer_copyright": "© :year :brand. Curated artisan goods for Australia.",
  "footer_payment_badges": ["Cash on Delivery"],
  "home_launch_offer": {"enabled": false, "badge": "INAUGURAL OFFER · 25% OFF", "title": "Celebrate Our Launch", "description": "Enjoy 25% off selected introductory ranges. Applied automatically at checkout.", "cta_label": "Shop Curated Range →", "cta_link": "#products-section", "ends_at": "2026-10-15T23:59:59+10:00", "expired_message": "Launch offer has concluded. Explore our full permanent collection below."},
  "home_popular_section": {"title": "Popular Right Now", "description": "A selection of pieces we're excited to bring to Australia.", "link_label": "Show All →", "link_url": "/products"},
  "home_categories_section": {"title": "Shop by Category", "description": "Explore fashion, home & living, natural jute, handcrafted pieces and thoughtful gifts.", "link_label": "View All Products →", "link_url": "/products"},
  "home_sourcing_card": {"kicker": "LOOKING FOR SOMETHING UNIQUE?", "title": "Request Custom Sourcing", "text": "Have a custom piece or unlisted item in mind? Tell us what you're looking for and we’ll source it.", "cta_label": "Make a Request", "cta_link": "/request"},
  "home_bulk_card": {"kicker": "VOLUME & EVENTS", "title": "Bulk & Corporate Orders", "text": "Planning a wedding, corporate gift set, or retail order? Request special volume pricing & custom variants.", "cta_label": "Request Bulk Order", "cta_link": "/bulk-order"},
  "home_newsletter": {"kicker": "STAY IN THE LOOP", "title": "Stay in the Loop", "text": "Be the first to know about new arrivals, special offers and upcoming collections.", "button_label": "Join the List"},
  "product_badge_labels": {"new": "NEW", "launch": "LAUNCH OFFER", "lowstock": "LOW STOCK", "preorder": "PRE-ORDER"},
  "payment_option_copy": {
    "card": {"label": "Credit or Debit Card", "title": "Online Payment", "desc": "Pay just :deposit now to pre-book your order.", "note": "Secure payment via Credit / Debit Card. Remaining :balance payable later.", "desc_mobile": "Pay :deposit now to pre-book.", "note_mobile": "Pay the remaining :balance later by card."},
    "cod": {"label": "Cash on Delivery", "title": "Cash on Delivery", "desc_delivery": "Pay the full amount when your order arrives.", "desc_pickup": "Pay the full amount when you collect your order.", "note": "No advance payment required."}
  },
  "request_response_times": {"sourcing": "24–48 hours", "bulk": "24 hours"},
  "page_meta": {
    "home": {"title": "Shaotal - Crafted for YOU", "description": "Discover thoughtfully selected fashion, home decor, natural jute, handcrafted pieces and gifts curated for Australian living."},
    "products": {"title": "All Products", "description": ""},
    "product": {"title": "Product Details", "description": "Handcrafted fashion, home decor, natural jute products and artisan pieces curated for Australia."},
    "checkout": {"title": "Checkout", "description": "Fast and secure Australian checkout. Complete your artisan-crafted order with delivery nationwide."},
    "account": {"title": "My Account", "description": "Manage your Shaotal profile, orders, wishlist, saved bag and sourcing requests."},
    "request": {"title": "Request Product Sourcing", "description": "Have a unique handcrafted product in mind? Tell us what you are after and Shaotal will source it and deliver it to your door."},
    "bulk_order": {"title": "Bulk & Corporate Orders", "description": "Request bulk volume pricing, corporate gift sets, wedding favours and custom product orders from Shaotal."},
    "verify_email": {"title": "Verify your email", "description": "Confirm your email address to finish creating your Shaotal account."},
    "contact": {"title": "Contact Us", "description": "Send a message to the Shaotal team about an order, a product or a request."},
    "shipping": {"title": "Shipping", "description": "Where Shaotal delivers, shipping costs and how to follow your order."},
    "returns": {"title": "Returns", "description": "What to do if something is not right with your Shaotal order."},
    "payments": {"title": "Payments & Pre-orders", "description": "How paying for a Shaotal order works: cash on delivery, the online payment deposit and pre-orders."},
    "terms": {"title": "Terms of Sale", "description": "How buying from Shaotal works: accounts, prices, payment and orders."},
    "privacy": {"title": "Privacy", "description": "What personal information the Shaotal website collects and how it is used."}
  }
}
The social URLs and Cloudinary paths are placeholders; use the real ones. products.description is empty today, as in the code.

7. Not found in the code
The request mentioned these, but the storefront doesn't use them anywhere today, so no key is proposed. If you want them, they are new features rather than moved values:

YouTube and WhatsApp links: there's no icon or link for either. Add a field to social_links plus an icon.
Hotline, WhatsApp number, business address: the only contact data is the existing contact_details (email, phone, hours), shown on /contact and in structured data, not in the header or footer. A new field (e.g. address, whatsapp) would extend that existing key. Showing contacts in the footer would be a design addition.
Opening hours already exist as contact_details.hours.
Announcement bar already exists as delivery_copy.announcement. The text is split into two lines on mobile at the first " · ".
8. StoreConfig changes these keys need
New shapes in StoreConfig::KEYS. Today it supports number, percent, int, bool, string, string list and flat objects. These keys also need:
a link/URL shape (site path or https only, rejecting javascript:). The Blade footer prints hrefs without the safeUrl() check the JS uses, so the check must happen at load.
lists of objects (footer_link_columns, {label, href} link lists)
positive int (logo width/height; int currently allows 0)
an ISO 8601 date-time (home_launch_offer.ends_at)
nullable objects (footer_logo). ? currently works only on scalar shapes.
Nested objects such as page_meta and payment_option_copy already validate.
These keys break every page if missing. Header and footer keys are read on every page, and every key is a required row with no fallback. One missing row takes the whole storefront down, not just one page. Seed all 22 before deploy and run storefront:deploy-check, or ship them in a later release than the admin screens.
The browser needs the values too. The footer, menu, badges and launch countdown are re-drawn by app.js/data.js. Storefront::boot() must pass these keys in SITE, and the hardcoded copies in data.js (FOOTER_LINKS, BADGE_MAP, the forced SITE.logo, the nav extras) and app.js (footer logo and text, offer date) must be removed.
Social links: one source only. The admin already writes site_settings social_*. Either move them to config_data and stop writing the old rows, or leave social links in site_settings and drop social_links from this list. Don't keep both.
Placeholders: :year/:brand and :deposit/:balance need replacing in one helper, like Delivery::text() does for :free_over.
9. What should stay hardcoded
Item	Where	Why it stays
Brand name, tagline, currency symbol, country code	config/storefront.php	Error pages (404, 500, 503) render them when the database is down, and they appear in Stripe payment descriptions and queued emails. A DB dependency there would turn a DB outage into a blank error page.
Favicons (.ico, 16/32 PNG, 180 Apple icon) and the error-page logo	layouts/store.blade.php:33-37, errors/layout.blade.php, public/assets/logos/	Several formats including .ico, used on error pages without a DB, and cached hard by browsers. Replace the files when the brand changes.
Policy page wording (terms, privacy, returns, shipping, payments)	resources/views/pages/info/*	Long legal text that needs owner and legal review and version history. If it should be editable, give it a proper content-pages table, not a JSON config row. Rates and rules inside it already come from config_data.
Interface labels (bottom nav, cart, wishlist, buttons, form labels and errors)	app.js, overlays, forms	Fixed parts of the design spec in design/, not business content.
Form limits (max lengths, max 50 items, max 100,000 qty)	RequestController	Technical validation tied to column sizes.
Badge codes, payment method codes, order statuses	Catalog::BADGES, PaymentMethods::KNOWN, OrderStatus	Shared contract with the admin app and the database enums. Only their display wording becomes editable.
Adelaide locality list	config/adelaide_localities.php	A large dataset. If it needs editing, give it a table, not a JSON value.
Stripe A$0.50 minimum, colours, gradients, fonts	Stripe::MIN_AMOUNT_CENTS, CSS tokens	Stripe's own limit, and design tokens that the design spec fixes.