=== Eventwright – Events Calendar & RSVP ===
Contributors: matosius
Tags: events, calendar, event calendar, rsvp, recurring events
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A fast events calendar with recurring events, RSVP and calendar feeds. Switch from The Events Calendar in one click and keep your links.

== Description ==

Eventwright is a clean, fast events calendar for WordPress. It looks right in your theme, works in the block editor, and every feature in this plugin is free.

**Moving from The Events Calendar?** Eventwright imports your events, venues, organizers, categories, recurring series and RSVP guest lists in one click. Your old links keep working: `/events/`, `/event/your-event/`, `/events/list/`, `/events/2026-12/`, dated links of recurring events, the `?ical=1` feed people subscribed to, and even the `[tribe_events]` shortcode in your pages.

= Calendar =

* Month view that turns into an easy day-by-day list on phones.
* List view with upcoming and past events, paging and category filter.
* "Upcoming Events" block for home pages and sidebars (list or cards).
* Works with block themes and classic themes. Styles follow your theme's fonts and colors, or switch them off and style it yourself.
* Fast: event dates live in their own indexed table, so big calendars stay quick.

= Events =

* Start and end time, all-day and multi-day events, per-event timezone.
* Recurring events: daily, weekly on chosen days, monthly on the same date or "the second Tuesday", yearly. End never, on a date, or after a number of times. Add extra dates or skip dates.
* Venues with address and map link, organizers with contact details.
* Cost, event website, online event link.
* Status: scheduled, cancelled, postponed or moved online (shown on the calendar and to search engines).
* Event settings in the block editor sidebar. The classic editor is supported too.

= RSVP =

* RSVP form on the event page, with places limit and "how many people".
* Confirmation email with an add-to-calendar link and a cancel link.
* Email to you (or the organizer) for every new RSVP or cancellation.
* Attendee list in the admin with filters and CSV export.
* For recurring events, guests choose a date and places are counted per date.
* Spam protection without CAPTCHAs.

= Calendar feeds and search engines =

* Subscribe links for Google Calendar, Apple Calendar and Outlook.
* "Add to calendar" links and a .ics file for every event.
* schema.org Event markup on every event page, so search engines can show your dates, place and price.

= Privacy =

Eventwright does not track visitors, load outside scripts, fonts or maps, or contact any outside service. Map links open only when a visitor clicks them. RSVP data stays in your WordPress database and works with the WordPress personal data export and erase tools.

== Installation ==

1. Install and activate Eventwright from Plugins → Add New.
2. A page called **Events** with the calendar is created for you.
3. Add events under **Events → Add event**.
4. Coming from The Events Calendar? Go to **Events → Import** and click **Import everything**. Check a few events, then deactivate The Events Calendar.

== Frequently Asked Questions ==

= Will my old event links still work after switching from The Events Calendar? =

Yes. The importer copies each event's slug and your events and event address settings. When The Events Calendar is deactivated, Eventwright answers the same addresses, including list and month views, dated links of recurring events, the subscribe feed and the `[tribe_events]` shortcode.

= Does the import change or delete anything in The Events Calendar? =

No. The import only reads. You can run it again (it updates instead of making duplicates) or undo it.

= What is imported? =

Events (including drafts and private events), venues, organizers, categories and tags, featured images, recurring series, and RSVP attendees. Paid ticket orders are counted and listed in the report, but not imported yet.

= Can I show the calendar on another page? =

Add the **Events Calendar** block, or use the shortcode `[eventwright_calendar]`. Options: `view="list"`, `category="music,talks"`, `filters="no"`, `per_page="20"`. For a short list use the **Upcoming Events** block or `[eventwright_list limit="5"]`.

= Can I change how the event page looks? =

Add the **Event Details** and **Event RSVP** blocks to an event to place them yourself. Theme developers can copy `templates/event-details.php` or `templates/rsvp-form.php` into `your-theme/eventwright/` and edit them.

= Does it sell paid tickets? =

Not in this version. Paid tickets through your own Stripe account, with no extra fee per ticket, are planned.

= Is it translated? =

All text is ready for translation through translate.wordpress.org.

== Screenshots ==

1. Month view in a block theme.
2. Phone view: the month turns into a day-by-day list.
3. Event page with details, add-to-calendar links and RSVP.
4. Event settings in the block editor sidebar.
5. Recurring event settings.
6. One-click import from The Events Calendar.
7. Attendee list with CSV export.

== Changelog ==

= 1.0.0 =
* First release.
