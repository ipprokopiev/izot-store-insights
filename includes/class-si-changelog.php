<?php
defined( 'ABSPATH' ) || exit;

/**
 * Дневник на промените, показван в Настройки → „Какво ново“.
 * Най-новата версия е първа. Видове: new (ново), improved (подобрено), fixed (поправено), security (сигурност).
 */
class SI_Changelog {

	public static function entries() {
		return array(
			'3.7.0' => array(
				'title' => __( 'Product performance', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Save product groups, filter by category and brand, compare periods and export to Excel.', 'store-insights' ) ),
					array( 'new', __( 'Explore revenue, conversion, cart and purchase rates, individual charts and high-traffic products with few orders.', 'store-insights' ) ),
				),
			),
			'3.6.9' => array(
				'title' => __( 'Update from What’s new', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Check for updates and install a new version directly from the top of What’s new or from Updates.', 'store-insights' ) ),
				),
			),
			'3.6.8' => array(
				'title' => __( 'Desktop report design', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'The active report stays visible in the desktop navigation. Period controls, charts and tables are easier to scan.', 'store-insights' ) ),
				),
			),
			'3.6.7' => array(
				'title' => __( 'Mobile dashboard redesign', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'See refresh time, switch charts from the title, and edit widgets and sections separately. Improved dark mode and larger touch controls.', 'store-insights' ) ),
				),
			),
			'3.6.6' => array(
				'title' => __( 'Traffic charts', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Orders have a separate labeled scale when shown with visitors or page views.', 'store-insights' ) ),
				),
			),
			'3.6.5' => array(
				'title' => __( 'Product traffic and sales', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'See cart additions and distinct orders per product in the product traffic report.', 'store-insights' ) ),
				),
			),
			'3.6.4' => array(
				'title' => __( 'Product traffic', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Compare page views and organic search entrances for selected products over a custom date range on desktop and mobile.', 'store-insights' ) ),
				),
			),
			'3.6.3' => array(
				'title' => __( 'Personal charts', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Choose chart types, sections and metrics. Your WordPress profile shares these preferences between the admin and mobile app.', 'store-insights' ) ),
				),
			),
			'3.6.2' => array(
				'title' => __( 'Dashboard widgets', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Choose a metric and period for each of four widgets to see daily and yearly sales and orders together.', 'store-insights' ) ),
				),
			),
			'3.6.1' => array(
				'title' => __( 'App icon badge', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'On supported devices the app icon counts new push notifications until you open the app.', 'store-insights' ) ),
				),
			),
			'3.6.0' => array(
				'title' => __( 'Personal dashboard', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Choose and reorder mobile dashboard metrics and sections. Switch between system, light and dark themes.', 'store-insights' ) ),
					array( 'improved', __( 'Pull to refresh on overview screens and return to your previous scroll position after viewing details.', 'store-insights' ) ),
				),
			),
			'3.5.5' => array(
				'title' => __( 'Mobile app performance', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Smaller dashboard previews, shared requests and lighter live updates. Orders across countries now use database pagination on legacy stores.', 'store-insights' ) ),
				),
			),
			'3.5.4' => array(
				'title' => __( 'A lighter load on the server', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'A new visit is recorded about 3 times lighter: right after the plugins load, without the theme, page builders and the init work of the other plugins, with 9 instead of 55 database queries. The next pages of a visit (track.php) write one row less.', 'store-insights' ) ),
					array( 'improved', __( 'Reports in the admin and in the phone app are kept for 10 minutes (today in the app – 2 minutes) – from 0.4–4 s down to 0.06 s. „Refresh now“ recalculates them; a new order or any change from the plugin clears them at once. Uses Redis or Memcached when the site has them.', 'store-insights' ) ),
					array( 'new', __( 'Settings → Load on the server: time to record a new visit and the next pages, server time per day, time of every report and the size of the tables – measured on your own shop.', 'store-insights' ) ),
					array( 'improved', __( 'More automated visits are left out: browsers driven by programs, pages loaded in advance by the browser, and more tools and scanners.', 'store-insights' ) ),
					array( 'improved', __( '„Live“ refreshes every 60 seconds in the admin and every 30 seconds in the app, only while it is open.', 'store-insights' ) ),
				),
			),
			'3.5.3' => array(
				'title' => __( 'Faster pages and checkout', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Fewer database queries on every page: the main settings load together with the WordPress options, the filament offer and the bot check look things up only where needed, and the visit counter reads one row instead of all options.', 'store-insights' ) ),
					array( 'improved', __( 'Faster checkout: phone notifications are sent after the customer already has the response.', 'store-insights' ) ),
					array( 'improved', __( 'New database indexes for orders, abandoned carts, events, blocked addresses and page views – faster reports and cron.', 'store-insights' ) ),
				),
			),
			'3.5.2' => array(
				'title' => __( 'Less database work', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Shared charts on mobile and desktop, batched order checks, fewer checkout writes and cached dashboard totals (one minute) and country lists (15 minutes).', 'store-insights' ) ),
				),
			),
			'3.5.1' => array(
				'title' => __( 'Lower memory use', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Admin screens and reports load on demand. Order checks run in the existing background job instead of the first admin request after an update.', 'store-insights' ) ),
				),
			),
			'3.5.0' => array(
				'title' => __( 'Product reviews for Google', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Settings → Product feeds → Product reviews for Google: a feed with the approved reviews and their stars for Google Merchant Center, matched to the products of the Google feed – for star ratings in Google Shopping and ads.', 'store-insights' ) ),
					array( 'improved', __( 'AI visibility → Fill in many at once with AI: download products or categories with fewer than 3, 5, 8 or 10 questions too. The file lists the questions they already have, so the AI adds only new ones.', 'store-insights' ) ),
				),
			),
			'3.4.0' => array(
				'title' => __( 'Profit, review requests and a weekly report', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Profit: a “Cost price” field in every product and variation (or WooCommerce’s own cost of goods), and rules “cost = X% of the price” per category. Sales shows gross profit, margin per product and sorting by profit; Sources shows the profit of every traffic source.', 'store-insights' ) ),
					array( 'new', __( 'Settings → Review requests: some days after an order is completed, the customer gets an email with a “Rate” button for each product.', 'store-insights' ) ),
					array( 'new', __( 'Settings → Weekly report: every Monday the week in three numbers and up to three things worth your attention – by email and on the phone.', 'store-insights' ) ),
					array( 'new', __( 'Connect AI – profit: the AI sees the most and least profitable products and the profit per traffic source.', 'store-insights' ) ),
				),
			),
			'3.3.0' => array(
				'title' => __( 'Delivery policy for Google', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'AI visibility → Product data: one delivery policy for the whole shop (name, price exact or “up to”, free from, preparation and delivery days). It goes into the shop’s Organization data and every product points to it – the way Google now recommends. No code in the theme is needed any more.', 'store-insights' ) ),
					array( 'improved', __( 'Delivery and returns in the product data work even when brand and barcode are turned off.', 'store-insights' ) ),
				),
			),
			'3.2.0' => array(
				'title' => __( 'AI that sees carts, traffic and writes articles', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Connect AI – carts and funnel: the AI sees the abandoned carts, the products left most often, where customers leave, the checkout errors and the product funnel (viewed → added → ordered) – without names, emails or phones of customers.', 'store-insights' ) ),
					array( 'new', __( 'Connect AI – traffic and AI visibility: traffic sources with their orders, the landing pages that sell, campaigns, visits and orders from ChatGPT and other assistants, and which AI bots read the shop.', 'store-insights' ) ),
					array( 'new', __( 'Connect AI – bulk SEO: SEO titles, meta descriptions and image alt texts for a whole category in one go, approved all at once.', 'store-insights' ) ),
					array( 'new', __( 'Connect AI – blog articles: the AI proposes an article with its SEO title and description; after approval it is saved as a draft that you publish yourself.', 'store-insights' ) ),
				),
			),
			'3.1.1' => array(
				'title' => __( 'New look of Connect AI', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Settings → Connect AI in the Insights style: counters, three steps that show how far you are, a copy button for the address, Claude and ChatGPT instructions as tabs and ready questions to copy.', 'store-insights' ) ),
					array( 'improved', __( 'Keywords → Changes from AI: “Approve” and “Reject” on every change, a counter of the selected, a length meter for SEO titles and descriptions, and clearer before/after boxes.', 'store-insights' ) ),
				),
			),
			'3.1.0' => array(
				'title' => __( 'Connect AI for SEO', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Settings → Connect AI: one address for Claude or ChatGPT (MCP connector). The AI sees the pages close to the top of Google, their searches and problems, reads products, articles and categories, and proposes SEO titles, meta descriptions, texts, questions and answers, image alt texts and related products.', 'store-insights' ) ),
					array( 'new', __( 'Keywords → Changes from AI: every proposal waits for your approval with before and after; approve, reject, and revert applied changes. A phone notification when new changes arrive.', 'store-insights' ) ),
					array( 'improved', __( 'The bot protection never blocks the AI connection: the log analysis counts it as yours and the Cloudflare rules leave /izot-mcp/ out.', 'store-insights' ) ),
				),
			),
			'3.0.0' => array(
				'title' => __( 'IZOT Insights 3', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'One app for the shop: statistics, bot protection with Cloudflare and log analysis, the checkout offer and the product transfer – the separate plugins are no longer needed. A new look in the dashboard and an iPhone-style app with all reports.', 'store-insights' ) ),
					array( 'fixed', __( 'When the phone is not signed in any more, the app no longer reloads endlessly: it says so and offers “Sign in”. When a security rule stops the phone, it shows the code it got.', 'store-insights' ) ),
					array( 'fixed', __( 'The log analysis treats addresses that use the IZOT Insights app successfully as yours, so your phone is never counted as a bot.', 'store-insights' ) ),
				),
			),
			'2.35.0' => array(
				'title' => __( 'Product transfer in Insights', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'New “Transfer” tab: export products with variations, attributes, images and IZOT Склад data to a file and import them on the same or another shop, with a check before anything is saved. It replaces the separate plugin “IZOT Product Transfer” – deactivate and delete it.', 'store-insights' ) ),
					array( 'improved', __( 'New look of the transfer: cards with icons, a drop zone for the import file, options as choice cards, clear counters in the check and an import bar that stays visible while you scroll.', 'store-insights' ) ),
				),
			),
			'2.34.1' => array(
				'title' => __( 'New name: Checkout offer', 'store-insights' ),
				'items' => array(
					array( 'improved', __( '“Filament offer” in Settings is now called “Checkout offer”.', 'store-insights' ) ),
				),
			),
			'2.34.0' => array(
				'title' => __( 'Filament offer at checkout', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'The separate plugin “Филаменти – предложение при поръчка” is now part of IZOT Insights: Settings → Filament offer. When the cart holds only spare parts or tools, a window offers the best-selling filaments before payment. The saved settings are kept.', 'store-insights' ) ),
					array( 'new', __( 'New statistics: how many customers saw the offer, how many added a filament and how many declined.', 'store-insights' ) ),
					array( 'improved', __( 'New Apple-style look of the window: a card that scales in on the computer, a sheet from the bottom on the phone that closes with a swipe down, products as tidy rows, and an “Add” button that turns into a green check.', 'store-insights' ) ),
				),
			),
			'2.33.0' => array(
				'title' => __( 'Bot protection counts from the server log', 'store-insights' ),
				'items' => array(
					array( 'security', __( 'The request limit now counts from the server log every 15 minutes by default – nothing is written to the database on a visitor request, so a bot attack can no longer overload the database through the counting.', 'store-insights' ) ),
					array( 'security', __( 'Links that combine “add to cart” with filter or sorting parameters (the pattern of the attack on 4 December) are refused at once, without any database write.', 'store-insights' ) ),
					array( 'new', __( 'Traffic analysis in Settings → Bot protection: reads the server access log, finds what bots crawl (filters, “add to cart” links, scripts, fake search engines, heavy addresses) and suggests up to 3 Cloudflare rules, which can be added with one click.', 'store-insights' ) ),
					array( 'improved', __( 'The limit of add-to-cart attempts per IP now counts only shoppers who already have a cart, so one-off requests from proxy networks write nothing.', 'store-insights' ) ),
				),
			),
			'2.32.0' => array(
				'title' => __( '“Notify me” like the shipping banner', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'The “Notify me when available” box on the product page now looks like the shipping banner: soft blue panel, bell icon, bold title with the note below it, a blue button.', 'store-insights' ) ),
				),
			),
			'2.31.0' => array(
				'title' => __( 'Everything from the computer in the app', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'New “More” tab in the app with the reports from the computer version: sales, products, audience, pages, sources, keywords and AI visibility, for the chosen period and countries.', 'store-insights' ) ),
					array( 'new', __( 'Bot protection in the app: blocked requests, switches for the protection, blocking and allowing IP addresses and the request limit.', 'store-insights' ) ),
					array( 'improved', __( 'The app looks and feels like an iPhone app: large titles, translucent bars, grouped lists, iOS switches, sheets that are dragged down to close, and a light and dark mode.', 'store-insights' ) ),
				),
			),
			'2.30.0' => array(
				'title' => __( 'Updates from GitHub', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Settings → Updates accepts a GitHub repository: the newest release with an attached .zip is offered as an update, and the checksum from GitHub is verified before installation. Private repositories work with a read-only token.', 'store-insights' ) ),
					array( 'improved', __( 'New look of Settings → Updates with the status of the newest version and short steps for publishing.', 'store-insights' ) ),
				),
			),
			'2.29.0' => array(
				'title' => __( 'Bot protection and Cloudflare in one place', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'The separate plugin “Bot protection (Cloudflare)” is now part of IZOT Insights: Settings → Bot protection. The settings, the token and the blocked addresses are kept – deactivate and delete the old plugin.', 'store-insights' ) ),
					array( 'improved', __( 'New look of the page: counters on top, colour labels for blocked and allowed addresses, the block durations as steps, the Cloudflare rule in a separate box.', 'store-insights' ) ),
					array( 'improved', __( 'Addresses stopped for too many requests are also written to “Blocked attempts” in the Blocking tab.', 'store-insights' ) ),
					array( 'fixed', __( 'Settings on a narrow screen no longer push the page sideways, and four counters are shown as 2 × 2 instead of 3 + 1.', 'store-insights' ) ),
				),
			),
			'2.28.0' => array(
				'title' => __( 'Bot protection and a new look', 'store-insights' ),
				'items' => array(
					array( 'security', __( 'New “Bot protection” in Blocking – it works even when country/IP blocking is off: fake Googlebot/Bingbot/GPTBot (not in the official IP list and failing the DNS check), scripts and attack tools, and optionally SEO and data crawlers get code 403.', 'store-insights' ) ),
					array( 'security', __( 'Limit attempts per IP: too many add-to-cart or checkout attempts (card testing, cart flooding) close the cart and the checkout for that address for 1 hour. Browsing stays open.', 'store-insights' ) ),
					array( 'new', __( 'Bots can no longer add to cart – also the good ones that follow “add to cart” links. This stops new fake carts at the source.', 'store-insights' ) ),
					array( 'new', __( 'Own User-Agent rules, a counter of stopped requests for every kind of protection, and “Check an IP” now also shows whether the address is an official crawler.', 'store-insights' ) ),
					array( 'improved', __( 'New look of the app: larger buttons for the thumb, clear status colours, a real dark mode, icons instead of emoji, loading placeholders instead of a spinner and keyboard support.', 'store-insights' ) ),
					array( 'improved', __( 'New look of the admin pages: header and menu in one bar, sections grouped by task, calmer selection colours, one style of labels, cleaner tables and better contrast.', 'store-insights' ) ),
					array( 'fixed', __( 'The score bars in Sources → site check were shown empty.', 'store-insights' ) ),
				),
			),
			'2.27.2' => array(
				'title' => __( 'Lighter visitor tracking', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Page views in an existing session are now recorded by a lightweight endpoint (track.php) that does not load the whole WordPress. This greatly reduces the server load and the “503 Service Unavailable” errors at busy times. New sessions and logged-in users are processed exactly as before.', 'store-insights' ) ),
				),
			),
			'2.27.1' => array(
				'title' => __( 'Fix for abandoned-cart notifications', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'When exactly one cart became abandoned, its phone notification was not sent and many warnings were written to the server error log.', 'store-insights' ) ),
				),
			),
			'2.27.0' => array(
				'title' => __( 'Review the links before saving', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Up-sells and cross-sells: after uploading the AI reply nothing is saved yet – a table shows for every product the current links and the new ones (added, staying, removed, left out), with a checkbox; “Save the selected” or “Cancel”.', 'store-insights' ) ),
					array( 'new', __( 'The batch can be “All” – every product in one file.', 'store-insights' ) ),
				),
			),
			'2.26.0' => array(
				'title' => __( 'Up-sells and cross-sells with AI', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Products → Up-sells and cross-sells with AI: download a batch with what customers really buy together and the whole catalog, give it to an AI assistant and upload the reply – the links are saved in all products at once.', 'store-insights' ) ),
					array( 'new', __( 'Every product id is checked (only existing products, never the product itself); the links can be added to the existing ones or replace them.', 'store-insights' ) ),
				),
			),
			'2.25.0' => array(
				'title' => __( 'Product funnel, checkout errors, repeat customers', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Products → Product funnel: viewed → added to the cart → ordered, for each product, with notes like “many views, few adds” or “added, but not bought”.', 'store-insights' ) ),
					array( 'new', __( 'Carts → Errors in the cart and at the checkout: the messages customers saw (postcode, card, coupon, delivery…), how many did not order afterwards, and a tip for each.', 'store-insights' ) ),
					array( 'new', __( 'Sales → Repeat customers: share of orders from returning customers, the usual time to the next order, the spend per customer, “Time to order again” and the best customers.', 'store-insights' ) ),
					array( 'fixed', __( 'Sales → Best-selling products: units and orders per product could show 1 when a product had several orders (the totals were right).', 'store-insights' ) ),
				),
			),
			'2.24.0' => array(
				'title' => __( 'Traffic chart in the app', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'App, card “Performance”: switch between “Sales” and “Traffic” – visitors and page views as lines, orders as bars with their own scale, revenue; touch the chart for the numbers of each day.', 'store-insights' ) ),
				),
			),
			'2.23.0' => array(
				'title' => __( 'Sections as tabs, sortable tables', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Long pages are split into sections shown as tabs – only the chosen one is visible, and the choice is remembered. The summary at the top stays visible.', 'store-insights' ) ),
					array( 'new', __( 'Tables: sort by clicking a column, the first 10 rows with “Show all”, and the header row stays visible while scrolling.', 'store-insights' ) ),
				),
			),
			'2.22.0' => array(
				'title' => __( 'Easier to read', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Pages are shown by their name (product, category, article) with the address in small letters, instead of long addresses.', 'store-insights' ) ),
					array( 'improved', __( 'Numbers in tables are right-aligned in narrow columns; rows are highlighted under the mouse; long explanations fold into one line with “More”.', 'store-insights' ) ),
					array( 'improved', __( 'The country filter shows only the flag; a small × next to it shows all countries again.', 'store-insights' ) ),
					array( 'improved', __( 'All tabs fit on one line on usual screens.', 'store-insights' ) ),
				),
			),
			'2.21.0' => array(
				'title' => __( 'Improve pages close to the top', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Keywords → Improve pages: pages at positions 4–20, sorted by the clicks they would win at position 3.', 'store-insights' ) ),
					array( 'new', __( 'For each page: a check of the real page for the chosen keyword (title, description, H1, address, first words, text length, subheadings, images, links, questions, structured data, noindex/canonical) with a score and concrete tasks; all keywords of the page and which are missing from the text.', 'store-insights' ) ),
					array( 'new', __( 'Internal link ideas: your pages that mention the keyword but do not link to the page. AI brief: the reply sets the SEO title and meta description (Yoast, Rank Math, SEOPress) and adds questions and answers.', 'store-insights' ) ),
				),
			),
			'2.20.0' => array(
				'title' => __( 'Questions and answers for many products at once', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'AI visibility → Fill in with AI: download one JSON with the next 10, 20 or 50 products (or categories) without questions – best sellers first – give it to an AI assistant and upload the reply; the questions are saved in all of them at once.', 'store-insights' ) ),
					array( 'new', __( 'Progress per products and categories; the filled ones drop out, so every download gives the next batch.', 'store-insights' ) ),
				),
			),
			'2.19.0' => array(
				'title' => __( 'Questions and answers with AI', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Questions and answers: “Download example JSON” – a file with the product, the real Google searches about it and clear instructions, to give to ChatGPT, Claude or Gemini.', 'store-insights' ) ),
					array( 'new', __( '“Upload JSON” fills in the questions from the AI reply (add to the existing ones or replace them); it also accepts a reply with ```json, other key names or schema.org FAQPage. For products and categories.', 'store-insights' ) ),
				),
			),
			'2.18.0' => array(
				'title' => __( 'Notifications on the phone', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Notifications in the app (bell at the top): new order, abandoned cart over an amount you choose, product running low or out of stock, new “Notify me” request. Tapping opens the order, cart or product.', 'store-insights' ) ),
					array( 'new', __( 'They work on Android and computers, and on iPhone from the installed app; with a “Send a test” button and on/off per device.', 'store-insights' ) ),
					array( 'improved', __( 'No shop data passes through Google or Apple: the push is empty and the phone fetches the text directly from your site with its own key.', 'store-insights' ) ),
				),
			),
			'2.17.3' => array(
				'title' => __( 'Install button always available', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'The “Install the app” button could disappear, because the browser’s signal came before the app had loaded. It is now caught at once.', 'store-insights' ) ),
					array( 'improved', __( 'The button is shown until the app is installed; where the browser cannot show its install window, it opens short steps for Android, iPhone and computer.', 'store-insights' ) ),
				),
			),
			'2.17.2' => array(
				'title' => __( 'App opens reliably after an update', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'The app could stay black after an update, because data saved by the previous version did not match the new screens. Saved data now carries the version and old copies are removed.', 'store-insights' ) ),
					array( 'improved', __( 'If something still goes wrong, the app shows a message with a “Clear and reload” button instead of an empty screen; page-cache and script-optimisation plugins no longer touch the app.', 'store-insights' ) ),
				),
			),
			'2.17.1' => array(
				'title' => __( 'Cleaner app header', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'App: the chosen country is shown only by the flag at the top, without the extra line; only the refresh button turns while loading.', 'store-insights' ) ),
				),
			),
			'2.17.0' => array(
				'title' => __( 'Performance chart in the app', 'store-insights' ),
				'items' => array(
					array( 'new', __( '“Performance” card in the app: Total / Gross / Net, paid orders, visitors, conversion and a line chart you can touch to see each value.', 'store-insights' ) ),
					array( 'new', __( 'New periods: this month and this year (by months), next to today, 7 and 30 days.', 'store-insights' ) ),
				),
			),
			'2.16.0' => array(
				'title' => __( 'List of “Notify me” requests', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Products → “Notify me” requests: every customer with email, product and variation, date and status (waiting, sent, cancelled), and whether they ordered after the email.', 'store-insights' ) ),
					array( 'new', __( 'Filters by status, search by email or product, and deleting a request. The number of waiting customers in “Viewed but out of stock” opens the list for that product.', 'store-insights' ) ),
				),
			),
			'2.15.0' => array(
				'title' => __( 'Countries in the app', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Country filter in the mobile app (button with a flag at the top) – for sales, orders, carts, visitors and Live.', 'store-insights' ) ),
					array( 'improved', __( 'The choice is shared with the admin on the computer: choose Bulgaria on the phone and the admin shows Bulgaria too, and the other way round.', 'store-insights' ) ),
				),
			),
			'2.14.0' => array(
				'title' => __( 'App with screens', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'The mobile app has a bottom menu: Dashboard, Live, Orders, Carts and Stock – everything opens inside the app.', 'store-insights' ) ),
					array( 'new', __( 'Order screen: customer with call and email buttons, address, products, totals and a status change with one tap.', 'store-insights' ) ),
					array( 'new', __( 'Cart screen with the customer’s journey on the site; product screen with stock that can be changed from the phone (also per variation); visitor screen.', 'store-insights' ) ),
				),
			),
			'2.13.0' => array(
				'title' => __( 'Pair with a phone', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Settings → Pair with a phone: scan a QR code and the mobile app opens already logged in, without a password.', 'store-insights' ) ),
					array( 'new', __( 'The code works once and for 10 minutes; a paired phone stays logged in for 90 days and can be disconnected from the list of paired phones.', 'store-insights' ) ),
				),
			),
			'2.12.0' => array(
				'title' => __( 'Mobile app', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Mobile app at /izot-app/ – install it from Chrome on Android: sales and orders, abandoned carts with “Call” and “Email” buttons, what runs out, visitors and sources.', 'store-insights' ) ),
					array( 'new', __( 'The phone number from the checkout is saved with the abandoned cart (like the email), so you can call the customer.', 'store-insights' ) ),
				),
			),
			'2.11.0' => array(
				'title' => __( 'AI visibility', 'store-insights' ),
				'items' => array(
					array( 'new', __( '“AI visibility” tab: visitors, orders and landing pages from ChatGPT, Perplexity, Gemini, Copilot, Claude and other assistants.', 'store-insights' ) ),
					array( 'new', __( 'Which AI bots read which pages, and whether robots.txt lets them in.', 'store-insights' ) ),
					array( 'new', __( 'Questions and answers for products and categories, suggested from real Google searches and marked for search engines and AI.', 'store-insights' ) ),
					array( 'new', __( 'Product data for Google and AI: brand, barcode, condition, delivery and return policy; /llms.txt for AI.', 'store-insights' ) ),
					array( 'fixed', __( 'Gemini is counted as an AI assistant (not as Google search); links with utm_source=chatgpt.com count as AI.', 'store-insights' ) ),
					array( 'fixed', __( 'A product feed regenerated at the moment a comparison site reads it is no longer empty.', 'store-insights' ) ),
				),
			),
			'2.10.0' => array(
				'title' => __( 'Product feeds', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Product feed for Pazaruvaj.com (the format of the Árukereső / Compari / Pazaruvaj group).', 'store-insights' ) ),
					array( 'new', __( 'Product feed for Google Shopping and Facebook/Instagram catalogs (Google Merchant Center format).', 'store-insights' ) ),
					array( 'new', __( 'Every variation is a separate offer; prices with VAT, promotions, stock, brand, barcode and attributes; links with UTM tags, so the visits show up in “Sources”.', 'store-insights' ) ),
				),
			),
			'2.9.0' => array(
				'title' => __( 'Clean-up of fake carts', 'store-insights' ),
				'items' => array(
					array( 'new', __( '“Carts” shows how many carts were probably made by bots (no email, no customer, no order and no page viewed) and deletes them with one click.', 'store-insights' ) ),
					array( 'new', __( 'Optional automatic clean-up every day.', 'store-insights' ) ),
				),
			),
			'2.8.0' => array(
				'title' => __( 'New Keywords page', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Content ideas from real searches – questions, comparisons, guides, settings, topics without a page and searches on the site with no result – with a one-click draft article.', 'store-insights' ) ),
					array( 'new', __( 'Rising, falling and new keywords compared with the previous period.', 'store-insights' ) ),
					array( 'new', __( 'Summary with clicks, impressions, CTR, position and a daily chart; share of searches with the brand (brand words in Settings → Google Search Console).', 'store-insights' ) ),
					array( 'improved', __( 'New layout: a section menu that stays on top, a keyword table with search, change per keyword and a filter for brand searches.', 'store-insights' ) ),
					array( 'fixed', __( 'The admin page no longer shifts sideways when the active tab is brought into view.', 'store-insights' ) ),
				),
			),
			'2.7.3' => array(
				'title' => __( 'Easier colour editing', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'The colour pickers now open correctly (the fields were showing as plain text).', 'store-insights' ) ),
					array( 'fixed', __( 'The “Save changes” button in “Back-in-stock alerts” saves reliably again (the preview was breaking the form).', 'store-insights' ) ),
					array( 'new', __( 'Ready-made styles with one click, colours grouped into “Box” and “Button”, a palette and a readability warning.', 'store-insights' ) ),
					array( 'improved', __( 'The preview also follows the texts as you type and stays visible while scrolling.', 'store-insights' ) ),
				),
			),
			'2.7.2' => array(
				'title' => __( 'Colours for “Notify me”', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Colour settings for the “Notify me when available” form: background, border, text, button and rounded corners, with a live preview.', 'store-insights' ) ),
					array( 'improved', __( 'An empty or invalid email is reported straight away, without sending the form.', 'store-insights' ) ),
				),
			),
			'2.7.1' => array(
				'title' => __( 'Faster to develop', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'The admin code is split into separate files per tab (includes/admin/). Nothing changes on screen; new features and fixes are quicker and safer.', 'store-insights' ) ),
				),
			),
			'2.7.0' => array(
				'title' => __( 'Back in stock and English source', 'store-insights' ),
				'items' => array(
					array( 'new', __( '“Notify me when available” on the page of out-of-stock products and variations, with an automatic email when the product is back.', 'store-insights' ) ),
					array( 'new', __( '“Viewed but out of stock” in “Products”: which out-of-stock products people look at or wait for, sales before running out and orders after a notification.', 'store-insights' ) ),
					array( 'improved', __( 'The plugin is now written in English with a full Bulgarian translation (bg_BG), like IZOT Склад.', 'store-insights' ) ),
				),
			),
			'2.6.3' => array(
				'title' => __( 'Menu with IZOT Suite', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'IZOT Insights sits under the main button again, now also when it is called “IZOT Suite”; the “IZOT” font is taken from it.', 'store-insights' ) ),
				),
			),
			'2.6.2' => array(
				'title' => __( 'Update server', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Updates come from webgdesign.net/updates/.', 'store-insights' ) ),
				),
			),
			'2.6.0' => array(
				'title' => __( 'Updates, stock and English', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Automatic updates: WordPress shows “Update” for IZOT Insights like for any plugin and can update it by itself. Every file is verified with a checksum.', 'store-insights' ) ),
					array( 'new', __( '“When they will run out” in “Sales”: stock, sales per week, how many days until each product runs out and how much to restock.', 'store-insights' ) ),
					array( 'new', __( 'Searches without results: what people search for on the site but do not find.', 'store-insights' ) ),
					array( 'new', __( 'English translation of the whole interface (according to the user’s language in WordPress).', 'store-insights' ) ),
					array( 'improved', __( 'Functions for IZOT Склад: sales per day and days until stock runs out for each product.', 'store-insights' ) ),
				),
			),
			'2.5.0' => array(
				'title' => __( 'Deleted orders', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'A deleted, trashed, cancelled, refunded or failed order is no longer counted in the statistics; if restored, it comes back.', 'store-insights' ) ),
					array( 'fixed', __( '“Sales” checks the current state of each order without waiting for WooCommerce Analytics to update.', 'store-insights' ) ),
					array( 'fixed', __( 'Orders deleted before the update are removed from the statistics automatically.', 'store-insights' ) ),
				),
			),
			'2.4.4' => array(
				'title' => __( 'Place in the menu', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'IZOT Insights sits in the menu right after the “IZOT” button, with the other IZOT apps.', 'store-insights' ) ),
					array( 'fixed', __( 'The menu label is now on one line, and “IZOT” uses the same font as the “IZOT” button.', 'store-insights' ) ),
				),
			),
			'2.4.2' => array(
				'title' => __( 'IZOT-style menu', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'The menu button: the old icon and the red label stay, while “IZOT” uses the brand font and style (bold, letter-spaced) with a red bar.', 'store-insights' ) ),
				),
			),
			'2.4.0' => array(
				'title' => __( 'Best-selling products', 'store-insights' ),
				'items' => array(
					array( 'new', __( '“Sales” section: the best-selling products from real orders – units, orders, net revenue, share and change vs. the previous period.', 'store-insights' ) ),
					array( 'new', __( 'A custom “from – to” period with a calendar, besides the preset periods.', 'store-insights' ) ),
					array( 'new', __( 'Excluding products from the statistics (with an icon in the table or by search) and restoring them with one click.', 'store-insights' ) ),
					array( 'new', __( 'Sorting by units or revenue and showing variations separately.', 'store-insights' ) ),
				),
			),
			'2.3.0' => array(
				'title' => __( 'IP addresses', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'The IP address is shown in the visitor profile, on each visit and in “Live”, with “Check” and “Block” buttons.', 'store-insights' ) ),
					array( 'new', __( '“IP addresses” setting: full, masked (without the last part) or off, and how many days to keep it (90 by default).', 'store-insights' ) ),
				),
			),
			'2.2.0' => array(
				'title' => __( '“Today” period', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'A new “Today” period (from midnight) for all reports; the chart is hourly from 00:00 and the comparison is with yesterday up to the same hour.', 'store-insights' ) ),
					array( 'new', __( 'A “Today” column in “Visited pages” – how many times each page was opened today, for any selected period.', 'store-insights' ) ),
				),
			),
			'2.1.1' => array(
				'title' => __( 'Filter everywhere', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'The “online” counter in the top bar and the section counters respect the selected countries.', 'store-insights' ) ),
					array( 'fixed', __( 'The section bar no longer shows an unnecessary vertical scrollbar on Windows.', 'store-insights' ) ),
					array( 'fixed', __( 'Bots that open “Add to cart” links no longer create fake abandoned carts.', 'store-insights' ) ),
				),
			),
			'2.1.0' => array(
				'title' => __( 'Dashboard widget', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'A WordPress dashboard widget: online now, visitors, pages, abandoned and recovered carts, sources, countries and the latest abandoned carts.', 'store-insights' ) ),
					array( 'new', __( 'Switching “Today / 7 days / 30 days” without reloading and comparison with the previous period.', 'store-insights' ) ),
				),
			),
			'2.0.0' => array(
				'title' => __( 'New interface', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'A new top bar with the brand, the version and an “online now” counter.', 'store-insights' ) ),
					array( 'new', __( 'Sections with icons that are not cut off on narrow screens, and a counter of new abandoned carts.', 'store-insights' ) ),
					array( 'new', __( 'A “First steps” card in the overview that guides you through setup step by step.', 'store-insights' ) ),
					array( 'new', __( 'This changelog and a notice after every update.', 'store-insights' ) ),
					array( 'improved', __( 'Explanations (ⓘ) for the main metrics.', 'store-insights' ) ),
					array( 'improved', __( 'Settings have a side menu, an always-visible “Save” button and a warning about unsaved changes.', 'store-insights' ) ),
					array( 'improved', __( 'Clearer empty states and tables that do not overflow on phones.', 'store-insights' ) ),
				),
			),
			'1.9.4' => array(
				'title' => 'ipinfo.io',
				'items' => array(
					array( 'fixed', __( 'The token field also accepts the whole address from the ipinfo dashboard; an already saved wrong token fixes itself.', 'store-insights' ) ),
					array( 'improved', __( 'Automatic detection of the plan (Lite, legacy free, Core) and showing what the token provides.', 'store-insights' ) ),
				),
			),
			'1.9.3' => array(
				'title' => __( 'Remembered filter', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'The country choice in the filter is remembered for each administrator.', 'store-insights' ) ),
				),
			),
			'1.9.2' => array(
				'title' => __( '24-hour chart', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'With the “24 hours” period the chart shows 24 hourly points instead of a week.', 'store-insights' ) ),
				),
			),
			'1.9.1' => array(
				'title' => __( 'Visitor profile', 'store-insights' ),
				'items' => array(
					array( 'fixed', __( 'The profile shows the cart and the real reason when no viewed pages were recorded.', 'store-insights' ) ),
				),
			),
			'1.9.0' => array(
				'title' => __( 'Customer journey and Google tips', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Customer journey for every cart: source, pages, time, adding to cart and where they left.', 'store-insights' ) ),
					array( 'new', __( '“Where they leave” – analysis of abandoned carts with specific advice.', 'store-insights' ) ),
					array( 'new', __( '“Keywords” tab with tips: words close to the top, low CTR, competing pages, products without impressions, product check.', 'store-insights' ) ),
				),
			),
			'1.8.0' => array(
				'title' => __( 'Good bots', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'The official IP lists of Google, Bing, Apple, DuckDuckGo, OpenAI and Perplexity are downloaded every day.', 'store-insights' ) ),
					array( 'new', __( 'These bots are not blocked and not counted in the statistics; the number of crawled pages is shown separately.', 'store-insights' ) ),
				),
			),
			'1.7.0' => array(
				'title' => __( 'Combined chart', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Visitors, pages and orders on one chart, with a separate axis for orders and toggles.', 'store-insights' ) ),
				),
			),
			'1.6.3' => array(
				'title' => __( 'Key upload', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'A clear message if a ZIP or another large file is chosen instead of the JSON key.', 'store-insights' ) ),
				),
			),
			'1.6.2' => array(
				'title' => __( 'Menu', 'store-insights' ),
				'items' => array(
					array( 'improved', __( 'Bold label and a red bar in the menu, in the style of IZOT Склад.', 'store-insights' ) ),
				),
			),
			'1.6.1' => array(
				'title' => 'Search Console',
				'items' => array(
					array( 'new', __( 'Uploading the JSON key by choosing or dragging the file, with a check before saving.', 'store-insights' ) ),
				),
			),
			'1.6.0' => array(
				'title' => __( 'Country filter', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Country filter for all reports.', 'store-insights' ) ),
					array( 'new', __( 'Abandoned carts by country with one click.', 'store-insights' ) ),
					array( 'improved', __( 'New pagination with page numbers and a choice of rows per page.', 'store-insights' ) ),
				),
			),
			'1.5.0' => array(
				'title' => __( 'Blocking', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Blocking by countries and IP addresses (CIDR, ranges, IPv6), for the whole site or purchases only.', 'store-insights' ) ),
					array( 'security', __( 'Cloudflare headers are accepted only from the Cloudflare network – the country cannot be faked.', 'store-insights' ) ),
				),
			),
			'1.4.0' => array(
				'title' => __( 'Keywords and charts', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Connection to Google Search Console – keywords, clicks, positions.', 'store-insights' ) ),
					array( 'new', __( 'Interactive charts, donut charts, mini trends and comparison with the previous period.', 'store-insights' ) ),
				),
			),
			'1.3.0' => array(
				'title' => __( 'Audience', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Geolocation, browser, OS and language; “Live”, “Audience”, “Products”, visitor profile.', 'store-insights' ) ),
					array( 'new', __( 'Path to purchase, activity map by hour and a list of broken links (404).', 'store-insights' ) ),
				),
			),
			'1.2.0' => array(
				'title' => __( 'Customer recovery', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Up to 5 emails in the series, coupons per step, quiet hours, frequency, minimum value, excluded roles.', 'store-insights' ) ),
					array( 'new', __( 'Visual email editor with preview and a shop notification for big carts.', 'store-insights' ) ),
				),
			),
			'1.0.0' => array(
				'title' => __( 'First version', 'store-insights' ),
				'items' => array(
					array( 'new', __( 'Visitors, pages, traffic sources, carts and abandoned carts.', 'store-insights' ) ),
					array( 'new', __( 'Automatic customer recovery emails with a personal coupon.', 'store-insights' ) ),
				),
			),
		);
	}

	public static function labels() {
		return array(
			'new'      => __( 'New', 'store-insights' ),
			'improved' => __( 'Improved', 'store-insights' ),
			'fixed'    => __( 'Fixed', 'store-insights' ),
			'security' => __( 'Security', 'store-insights' ),
		);
	}
}
