/**
 * Woodev Pickup Panels — the framework-owned presentation layer that sits
 * ON TOP of a pickup map provider: the viewport list, the point card, and
 * (Task 15/16) the search view and type filter. A map provider (Yandex,
 * embedded, …) draws ONLY the map surface — clustering, placemarks, the
 * camera — and hands groups/points to this object through its public
 * methods; it never renders point details itself (D-4 operator rejection of
 * the ymaps balloon: information about a point belongs in a side panel, not
 * a balloon owned by one specific map library).
 *
 * A "group" is `{ key, lat, lng, typeCode, size, points: [...] }`, the shape
 * `pickup-geo.js`'s `groupByPosition()` returns — several co-located points
 * (a PVZ and a postamat in the same building) arrive as ONE group. Panels
 * receive groups, never bare points.
 *
 * ESCAPING (two rules, opposite directions — see the project's own gotcha on
 * this): point display fields (`name`, `address`, `short_address`,
 * `locality`, `instruction`, `work_time`, `schedule_rows`, `payment_methods`, `services`,
 * `type.label`, `point_short_name`, …) arrive from PHP ALREADY `esc_html()`-escaped
 * (`Pickup_Point::to_browser_array()`) and are written into `innerHTML`
 * AS-IS, so the browser's own parser decodes the entity (a point named
 * `ПВЗ "Ромашка"` round-trips correctly). i18n labels and
 * `point.selectable.reason` are the OPPOSITE: plain, unescaped strings, never
 * concatenated into an HTML string here — every place this file shows one, it
 * is assigned via `textContent`, which is inherently injection-safe and needs
 * no entity decoding (it was never escaped to begin with). Mixing these two
 * up in either direction is exactly the bug class both rules exist to
 * prevent: showing the customer a literal `&quot;`, or opening a markup hole
 * through an i18n string a filter could return unsanitised.
 *
 * A MISSING i18n KEY RENDERS BLANK, NEVER A HARDCODED RUSSIAN DEFAULT that
 * happens to read the same — see {@see text} — because a fallback would mask
 * a PHP/JS i18n-key mismatch instead of surfacing it (the same I1 rule
 * `pickup-mount.js` and `map-provider-yandex.js` already carry).
 *
 * ACCENT COLOURS are delivered on `config.accentColor`/`accentFillColor`/
 * `accentContrastColor` (top level, not inside `mapConfig` — Task 8B/D-15, split into
 * three by issue #203) and applied through the CSSOM via `pickup-geo.js`'s `safeColor()`,
 * never a generated `<style>` block or a string-built `style=` attribute — see
 * {@see applyAccentColor}. Every value is already DERIVED and sanitised server-side
 * (`Pickup_Handler::resolve_accent_fill_color()`/`resolve_accent_contrast_color()`, issue
 * #203); the client re-validates via `safeColor()` too, deliberately, because a filter can
 * return garbage and the server check is not authoritative on the client — but never
 * recomputes the derivation itself. `contrastFor()` still exists in `pickup-geo.js` (and is
 * still tested) for the identity contrast decision; it is not part of this pipeline.
 *
 * EVENT SEMANTICS: `on( event, cb )` ADDS a listener — a second `on()` call
 * for the same event fires BOTH callbacks, it never replaces the first. This
 * matches a plain DOM-style emitter and avoids a caller silently losing a
 * handler it registered earlier; Task 20 (the mount wiring) relies on this.
 *
 * `cardOpened` (Task 10, spec V-10 — REVISED in the SP-5 round-2 live review, see the plan's D6):
 * emitted by `openCard()` for EVERY route to a card — a marker click, a sidebar row, a search
 * result, "show the nearest", the reopen-restore — carrying `{ group, pointId, origin }`. `origin`
 * is the caller's own label for which route this was
 * (`'marker'|'list'|'search'|'nearest'|'restore'`); every internal call site
 * in THIS file passes `'list'` (the sidebar row builders, below) — a search-result pick and
 * "show the nearest" route through `openCard()` from OUTSIDE this file (the mount, in response to
 * `searchPointPicked`/`searchAddressPicked`/`showNearestRequested`), so THEIR label is that
 * caller's responsibility, not this file's. `cardOpened` exists so a listener can react to "this
 * point became the subject" without caring who asked, AND — this is what `origin` is actually FOR —
 * so it can tell a marker click apart from every other route: round-2's live rig review found that
 * neither reference treats them identically the way the original V-10 sentence claimed. A marker
 * click only PANS the camera (zoom untouched); a sidebar row, a search pick, and "show nearest" all
 * zoom in; `'restore'` (the mount reopening on a previously chosen point, 06.08.2026) moves the
 * camera not at all, since `setPoints( groups, { focus } )` already did that BEFORE the draw.
 * `map-provider-yandex.js`'s `focusGroup( key, { zoom: 'marker' !== origin } )` is what
 * reads this field. The original V-10 text ("a marker click and a sidebar row click must behave
 * identically") is WRONG and this file does not restore it. Emitted BEFORE the card renders, so the
 * asynchronous camera flight and the synchronous DOM land together rather than the map lurching
 * after the card is already readable.
 *
 * `anchorCleared` (Task 20, D-6): before this event existed, `setAnchor( null )` emitted NOTHING
 * of its own — a caller polling for "did the customer just clear their search" had no signal to
 * poll (the reset control that used to call `setAnchor( null )` for the customer was deleted in
 * Task 7, spec V-11, along with the header it lived in). Task 11's search layout reset button
 * (below) does NOT call `setAnchor( null )` itself — it only emits `searchReset`. `setAnchor( null )`
 * emits this event EVERY time it is called with a falsy `latLng`, so a listener can drop whatever
 * provider-side state belongs to the search — the mount wires `anchorCleared` straight to the map
 * provider's own `clearAddress()`, which is what actually removes the "your address" pin (see
 * `map-provider-yandex.js`'s own docblock on why THAT file, not this one, owns dropping it).
 * `setAnchor( latLng )` with a non-null value never fires it.
 *
 * Issue #163 (once the anchor became "the open-time viewport centre, set once", not "the map
 * centre, live"): the mount's `searchReset` listener no longer calls `setAnchor( null )` at all —
 * it falls the anchor BACK to the open-time one instead (`setAnchor( initialAnchor )`, a non-null
 * value), so the list never loses its ordering just because a search was dropped. `clearAddress()`
 * still runs on `searchReset`, directly, unconditionally — never gated behind `anchorCleared` any
 * more, since nothing today calls `setAnchor( null )` to fire it through that route. The event
 * itself is untouched: it still exists, still fires on a falsy `latLng`, for whichever future
 * caller needs "the anchor was cleared, not just moved" as a distinct signal from "the anchor
 * moved to the open-time centre".
 *
 * SORTING HAS ONE RULE, NOT TWO MODES: both the list and any future search
 * result are ordered by distance from a SINGLE anchor point set via
 * `setAnchor()` — the centre of the initial viewport, set ONCE when the
 * picker opens (`pickup-mount.js` reads it from the map provider's
 * `getCenter()` the first time `visibleChange` fires — see that method's own
 * docblock), a searched address when a search is active (Task 15 sets it the
 * same way). Distances render from the FIRST list render onward, not only
 * after a search (issue #163) — the open-time anchor is always there.
 * Panning/dragging the map does NOT move the anchor: a live map-centre
 * anchor was considered and rejected for #163, because `boundsChange` is
 * emitted on the `viewport` strategy ONLY (`map-provider-yandex.js`), so
 * `bulk` would have had no event to follow it with — "one rule, not two
 * modes" would have become exactly two. With no anchor at all (never
 * reachable in practice today, see {@see Panels.prototype.setAnchor}), the
 * list keeps the caller-supplied order verbatim (deterministic — it never
 * reshuffles on its own between calls with the same input).
 *
 * THE RENDERED LIST IS CAPPED AT {@see LIST_CAP} ITEMS — silently dropping the tail is not
 * acceptable (spec), so the cap keeps the HEAD of the caller-supplied/sorted order, never an
 * arbitrary subset of it; there is no header left to surface a `{cap}+` count through (Task 7,
 * spec V-11), so this is now purely a rendering-cost guard, not a customer-visible statement.
 *
 * TAB LABELS (co-located groups, D-4; renumbered issue #199): one tab per VISIBLE point
 * (never a filtered-out one). Each point's BASE label is `point.point_short_name` when the
 * domain supplied one, else `type.label` — the framework's own numbering then applies ONLY
 * where two or more VISIBLE points resolve to the SAME base label, appending ' N' (1-based,
 * in visible order) to just that colliding subset; a base label unique among the visible
 * points renders bare. See {@see buildTabs} for the full algorithm and why it replaced the
 * old whole-group name fallback.
 *
 * THE SEARCH VIEW (Task 15, D-6; layout by Task 11, spec V-6): `renderSearchResults( { points,
 * addresses } )` renders TWO independent sections — matching points from the already-loaded
 * pool, and address suggestions from the geocoder — each OMITTED ENTIRELY (not shown as an empty
 * heading) when its own list is empty; when BOTH are empty it renders `text( config, 'noResults' )`
 * instead of an empty box. Picking a point emits `searchPointPicked` with the point id; picking an
 * address emits `searchAddressPicked` with its INDEX into the caller's own result array, never the
 * address object itself, because the caller (Task 12's `SearchControl` wiring) is the one holding
 * the geocoder response and resolving it. A geocoder `displayName` is untrusted, runtime,
 * third-party text — UNLIKE a point field, it is NOT pre-escaped — so it is written via
 * `textContent`, never `innerHTML`; point fields inside the same results stay on the usual
 * already-escaped/`innerHTML` side of the split.
 *
 * THE RESULTS BOX LIFECYCLE (SP-5 round 2, plan D1a/D1e) — it used to never close: the map
 * provider's `clearAddress()` used to emit an EMPTY `searchResults`, which this file's own
 * `renderSearchResults()` dutifully un-hid and filled with `noResults` — the clear round-trip
 * re-opened the box it had just been told to close. The provider now emits `searchCleared` instead
 * (see `map-provider-yandex.js`) and the mount wires that to {@see Panels.prototype.hideSearchResults}
 * — a SEPARATE method from `renderSearchResults()`, never routed through it — so an empty result
 * from a genuinely completed search (which DOES still show `noResults`, unchanged) and "the search
 * was cleared" (which shows nothing at all) can no longer be confused for one another.
 * `hideSearchResults()` empties and hides the box and is the ONE thing every closing route calls:
 * picking a point, picking an address (both below), the reset button's own click handler,
 * `focusout` of the search wrap once focus leaves it ENTIRELY — a `relatedTarget` outside the wrap
 * (a NULL `relatedTarget`, focus leaving the document altogether — an alt-tab, a click on browser
 * chrome — deliberately does NOT count as leaving; treating it as "leave" would blank the results
 * out from under a customer who only switched tabs mid-search) — and, round 4, a `click` anywhere
 * OUTSIDE the search wrap: `focusout` alone missed the customer's actual dismissal gesture, a
 * click on the MAP, which does not move DOM focus at all. See
 * {@see Panels.prototype.buildSearchLayout}'s own docblock for the outside-click listener, which
 * reuses the exact pattern {@see ensureFilterEl} already established for the filter menu.
 *
 * THE CLEAR GLYPH (round 2, D1c) is an inline `<svg>` authored in THIS file
 * ({@see CLEAR_ICON_SVG} — Lucide's `x` geometry, ISC-licensed, redrawn, same convention
 * `map-provider-yandex.js` set with `PIN_DEFAULT`/`PIN_ACTIVE`) — not the CSS `content: '\2715'`
 * emoji it replaces, which the operator called "стиль аля web 2000".
 *
 * NO SUBMIT BUTTON (operator, 07.08.2026). The field used to carry a magnifier, kept sane by a
 * three-reason disabled state machine. With live suggestions on screen its only job was "guess the
 * best match for me", which is strictly weaker than picking the row you actually want — and it was
 * never the only way in, because the magnifier and Enter were ONE path (the form's `submit`
 * event). Removing the button removed a control, not a capability: Enter still resolves the top
 * suggestion, and a phone keyboard's own "Перейти" key submits the form the same way. The
 * `updateSubmitState`/`_searchSubmitSpent`/`setSearchBusy` machinery existed only to service the
 * button and went with it; re-entry while a round trip is in flight is guarded by the mount, which
 * is what owns that round trip.
 *
 * The results container itself (`this._searchResults`) is NOT built by `render()` any more — it is
 * one of the elements {@see Panels.prototype.buildSearchLayout} builds inside its own detached
 * `SearchControl` layout (Task 11 REPLACED the plain `.woodev-pickup-search` div `render()` used to
 * append as a sibling of the list body: two parallel search UIs would have meant two things a
 * customer could type into). `renderSearchResults()` is therefore a no-op until
 * `buildSearchLayout()` has been called at least once — the layout is built on demand (Task 12
 * hands it to ymaps, which decides where it actually lives), so calling it before that must not
 * throw.
 *
 * `setAnchor( latLng, label )`'s second argument still has no DOM effect (Task 7, spec V-11, deleted
 * the list header it used to feed, along with the reset control the header carried — neither
 * reference has one, and the header stated something the customer could already see). V-11's
 * replacement for that reset control is Task 11's search-field reset button (below), which clears
 * the INPUT, not the anchor label; feeding `label` back into the input's own displayed value (so a
 * searched address re-shows there) is left to the mount (Task 20) — `label` today is stored only so
 * the anchor itself keeps sorting the list.
 * `showNothingNearby( { distanceMeters, name } )` is the explicit "empty map"
 * state (never a silently empty result): it names the nearest point and its
 * distance and offers to show it anyway, rather than leaving the customer to
 * conclude there are no points at all.
 *
 * THE TYPE FILTER (Task 16, reworked Task 13, reworked again SP-5 round 2 — D2/D-10/V-8; the
 * last-type control reworked again issue #243):
 * `setTypes( types )` accumulates distinct `{ code, label }` pairs FIRST-SEEN across every call
 * and renders the filter control once a SECOND distinct type has ever been seen — and, once shown,
 * it never disappears again, even if a later call reports only one type (a momentary single-type
 * viewport must not flicker the control away). The last CHECKED type cannot be unchecked (the
 * Yandex reference's own rule): its checkbox is `disabled` and its row carries `data-locked="true"`
 * — see {@see isFilterCodeLocked}/{@see syncFilterRowLocks}. (Issue #243: a PREVIOUS version of
 * this rule let the click happen and reverted the checkbox afterwards — a permanently clickable
 * control that visibly flicks off and back on with no explanation reads as a bug;
 * `handleFilterCheckboxChange()`'s own revert-and-refuse guard survives only as defence in depth
 * against a bypass of `disabled`, e.g. a script forcing the DOM state directly.) DELIBERATELY NO
 * EXPLANATORY TEXT anywhere on the locked control — an operator decision (issue #243 follow-up):
 * a `title` hint was built and then removed again after two independent reviews found it
 * unreachable by keyboard, assistive tech, or touch (a `disabled` element is out of the tab order,
 * and `title` has no touch equivalent), and the operator's own call, verbatim, was «не нужно
 * ничего показывать. Заблокирована и всё» — show nothing at all, blocked is blocked. That remark
 * is CASE-SPECIFIC and must not be generalised into a project rule (the operator said so in as
 * many words, 18.08.2026: «я бы вообще назвал это исключением. Там где подсказки нужны, мы их
 * показываем»); it holds HERE because the customer just unticked the control that disabled this
 * one and sees the causality, and because of the accessibility finding above. Do NOT
 * reintroduce a `title`/`aria-label`/tooltip here without a fresh operator decision to that effect
 * — `disabled` alone is the whole signal, native and already accessible via the platform's own
 * disabled-control semantics, and adding text back would silently reopen the exact half-solved
 * accessibility gap this decision closed by removing the text entirely. Either way, an empty
 * selection would read to the customer as "no pickup points exist" (see the file docblock's own
 * operator-instruction note, immediately below the reference's opposite "empty means unfiltered"
 * behaviour is deliberately NOT copied). Every row (`.woodev-pickup-filter__row`) carries
 * `data-checked="true"|"false"`, kept in sync with its own checkbox on every accepted change, for
 * T4's styling to key off.
 *
 * THE BADGE'S 3+ RULE (round 2, D2 — the operator's own live-review finding): the TOGGLE
 * (`.woodev-pickup-filter__toggle`) carries `.is-filtered` whenever the selection is PARTIAL
 * (strictly fewer selected than known), full stop — that alone is the whole "something is
 * filtered" signal. The numeric count badge is a SEPARATE, stricter thing: it shows only once
 * there are 3+ known types AND the selection is partial. With exactly two known types (this
 * plugin's own fixture: `PVZ`, `POSTAMAT`) "partial" can only ever mean "1 of 2 selected" — the
 * badge is arithmetically incapable of ever reading as anything but a permanently-stuck "1", which
 * is precisely what the operator saw and reported as broken. `typeFilterChange` carries the
 * selected codes as a plain array; whether that becomes a client-side filter or a server refetch
 * is the caller's decision (Task 20), not this file's.
 *
 * THE FILTER ALSO GATES WHICH POINTS THIS FILE RENDERS (round 3, coordinator fix — the rig found
 * "the filter applies to the map but not to the sidebar list"): the map provider filters by
 * GROUP — a group's type is its first point's type — so a co-located group holding, say, a PVZ
 * and a postomat correctly STAYS on the map once `POSTAMAT` is unchecked (the group still has a
 * visible PVZ); but the individual postomat POINT inside that group must stop being offered
 * anywhere a customer could still pick it. That is point-level filtering, and this file is the
 * only place that renders individual points, so {@see pointPassesFilter}/{@see filterGroupPoints}
 * live here, not in the map provider. Both the sidebar list ({@see buildListItem}/
 * {@see renderListBody} — a group with zero surviving points renders no row) and the card's tab
 * bar ({@see buildTabs}, {@see renderCard}'s own fallback-or-close logic) apply the same rule.
 * `handleFilterCheckboxChange()` re-renders the list body and any open card SYNCHRONOUSLY on
 * every accepted change — never waits for the next `setVisible()` viewport update, since a
 * customer un-checking a type with no map movement in between must see the list update
 * immediately, not on the next pan/zoom.
 *
 * THE CONTROL'S HOME (Task 13, spec V-8): the filter is one button (`.woodev-pickup-filter__toggle`,
 * carrying the badge) plus one hidden dropdown menu (`.woodev-pickup-filter__menu`) — Russian
 * Post's own shape — and it is built LAZILY, the first time `setTypes()` ever sees a second
 * distinct type, never eagerly in `render()`. Where it attaches depends on whether
 * {@see Panels.prototype.buildSearchLayout} ever ran and actually built a control (it returns
 * `null` when the plugin disabled search, spec V-6): when it did, the filter becomes a SIBLING of
 * `.woodev-pickup-search` inside that SAME detached layout — one `SearchControl`, two menus,
 * neither owning the other's geometry — because that is genuinely how the reference wires it
 * (`state`, not two independently-positioned ymaps controls). When search is disabled the filter
 * has no search layout to live beside, so it falls back to being appended to the list panel
 * instead (its Task 16 home) — a carrier with a locked-down geocoding budget but two-or-more point
 * types is a real combination (spec), and "no control at all" is worse than "the control lives
 * somewhere slightly different". Opening either menu closes the other, matching the reference's
 * `menu--open` behaviour — see `buildSearchLayout()`'s toggle handler and `renderSearchResults()`.
 *
 * TWO i18n KEYS, TWO DIFFERENT JOBS: `allTypes` labels the TOGGLE BUTTON itself (an
 * always-present, accessible name for "the point-type filter control" — PHP already reserves this
 * key for the Task 13/14 map-provider scripts, see `class-pickup-handler.php`), `filterTypes`
 * titles the MENU once it opens (Task 16's original, unchanged key/string). Neither is a fallback
 * for the other; a missing key still renders blank per rule I1.
 *
 * MANAGER MODE (#710 D3, operator decision 28.09.2026): `config.mode === 'manager'` is the ONE
 * switch for the admin order wizard's copy of these panels — permanent sidebar, «← К списку»
 * instead of ✕, «Выбрать»/«Выбрано» instead of the checkout prompt. The full list of what it
 * changes, and why nothing else, is on the constructor's `_managerMode` field; the storefront
 * never sets the flag and every branch on it is additive to the checkout's behaviour, never a
 * change to it.
 *
 * UMD-ish dual export (matches every sibling SP-5 frontend file):
 *   - Browser global: window.WoodevPickupPanels = Panels
 *   - CommonJS:       module.exports = Panels  (for jest)
 *
 * @file
 * @since 2.0.2
 */

( function() {
	'use strict';

	/**
	 * `pickup-geo.js`'s exports — read off `window` when it was loaded as a
	 * sibling `<script>` (the real, enqueued browser case: Task 20 declares
	 * it a hard dependency), otherwise required directly by relative path —
	 * the case a jest test exercises when it requires this module WITHOUT
	 * first requiring `pickup-geo.js` itself for its `window` side effect.
	 *
	 * @type {Object}
	 */
	var geo = ( 'undefined' !== typeof window && window.WoodevPickupGeo ) ||
		( 'function' === typeof require ? require( './pickup-geo' ) : null );

	/** @type {number} maximum number of groups actually rendered into the list body — see the file docblock. */
	var LIST_CAP = 300;

	/** @type {string} fallback text colour, used only when `config.accentColor` is absent/unsafe. */
	var DEFAULT_ACCENT = '#06aedd';

	/**
	 * Fallback fill colour, used only when `config.accentFillColor` is absent/unsafe — the
	 * darkened surface {@see DEFAULT_ACCENT} resolves to on the server (issue #203,
	 * `Pickup_Handler::derive_accent_fill()`). A pinned LITERAL, not a client-side
	 * recomputation: the derivation (darken-to-30%-then-black WCAG algorithm) runs
	 * server-side exactly once and ships its result — see {@see applyAccentColor}'s own
	 * docblock for why. Must agree with `Pickup_Handler::DEFAULT_ACCENT_COLOR`'s own derived
	 * fill, the same "all three must agree" contract `pickup.css`'s file docblock already
	 * documents for the accent/contrast pair.
	 *
	 * @type {string}
	 */
	var DEFAULT_ACCENT_FILL = '#047a9b';

	/**
	 * Fallback contrast colour paired with {@see DEFAULT_ACCENT_FILL} — see that constant's
	 * own docblock.
	 *
	 * @type {string}
	 */
	var DEFAULT_ACCENT_CONTRAST = '#ffffff';

	/**
	 * @type {number} debounce (ms) between the last keystroke and the `searchType` event —
	 * {@see Panels.prototype.buildSearchLayout}.
	 */
	var SEARCH_DEBOUNCE_MS = 300;

	/**
	 * @type {string[]} the `showMessage()` keys with nothing to retry — see that method's own
	 * docblock for why these are the exception rather than the rule.
	 */
	var NO_RETRY_MESSAGE_KEYS = [ 'emptyLocality', 'emptyInView', 'zoomIn', 'cityUnresolved' ];

	/** @type {number} minimum query length before point matching fires at all (spec V-6). */
	var SEARCH_MIN_CHARS = 3;

	/**
	 * The gap between the floating panels' right edge and the stage's own right edge (#168) —
	 * `pickup.css`'s `right: 16px` on `.woodev-pickup-list`/`.woodev-pickup-card`, matching the
	 * search field's own `16px` inset. Mirrored here because {@see setStageOpen} reports the strip
	 * the panel occupies MEASURED FROM THE STAGE EDGE, which is the panel's width plus this gap;
	 * that number becomes ymaps' `map.margin` reservation, and a reservation smaller than the thing
	 * it stands for is the `ymaps-margin-area-needs-explicit-width` defect all over again.
	 *
	 * Applied unconditionally, INCLUDING below the ≤782px breakpoint where the media query zeroes
	 * the gutter and the panel goes full-bleed again — deliberately, not by oversight. Reading the
	 * breakpoint from JS would duplicate a number the stylesheet owns, and there is nothing to
	 * gain: at that width the panel already covers the entire map, so the reservation is degenerate
	 * (no usable area either way) and 16px past the map's own edge changes nothing anyone can see.
	 *
	 * @type {number}
	 */
	var PANEL_GUTTER_PX = 16;

	/**
	 * Lucide's `filter` glyph (ISC-licensed), used as-is — the same "redraw/reuse a Lucide shape"
	 * convention `map-provider-yandex.js` established for the marker pins (spec V-9). Purely
	 * decorative: `currentColor` inherits the toggle button's own text colour, and the button
	 * carries its own `aria-label` (see {@see Panels.prototype.buildSearchLayout}) rather than
	 * relying on the glyph to convey meaning.
	 *
	 * @type {string}
	 */
	var FILTER_ICON_SVG = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' +
		'<path fill="currentColor" d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z"/>' +
		'</svg>';

	/**
	 * Lucide's `x` glyph (ISC-licensed, redrawn) — the reset button's icon (D1c), replacing the CSS
	 * `content: '\2715'` (✕) glyph.
	 *
	 * @since 2.0.2
	 * @type {string}
	 */
	var CLEAR_ICON_SVG = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" ' +
		'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' +
		'<path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';

	/**
	 * Lucide's `info` glyph (ISC-licensed, redrawn) — the hint button next to the card's
	 * "Opening hours" heading (#152). Decorative: the button carries its own `aria-label`.
	 *
	 * @since 2.0.2
	 * @type {string}
	 */
	var INFO_ICON_SVG = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" ' +
		'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' +
		'<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>';

	/**
	 * The framework's own built-in point-type glyphs (issue #195, operator decision) — the
	 * sidebar list row and the point card's chip now ALWAYS show one of these, replacing the
	 * old "plugin supplies a marker URL or nothing renders" contract (see {@see pointGlyphMarkup}).
	 * A teardrop marker pin is a POINTER AT A COORDINATE; shrunk into a list row there is
	 * nothing left to point at, so the framework draws two flat, square glyphs instead —
	 * `warehouse` (a staffed point) and `package` (a parcel locker) — geometry taken verbatim
	 * from Lucide (ISC-licensed: https://lucide.dev/icons/warehouse,
	 * https://lucide.dev/icons/package; https://github.com/lucide-icons/lucide, `icons/
	 * warehouse.svg` / `icons/package.svg`), matching the "redraw/reuse a Lucide shape"
	 * convention {@see FILTER_ICON_SVG}/{@see CLEAR_ICON_SVG} above and the map's own marker
	 * pins already established.
	 *
	 * Deliberately carry NO `width`/`height` attribute of their own, unlike the two constants
	 * above — this pair renders at TWO different sizes (the list row's icon, the card's larger
	 * chip), so the CONSUMING element's own CSS sizes the svg (`width: 100%; height: 100%` on
	 * `.woodev-pickup-list__icon svg` / `.woodev-pickup-card__chip-icon svg`, pickup.css) rather
	 * than a fixed intrinsic size baked into shared markup that would be wrong for one of the two.
	 * `stroke="currentColor"`, `fill="none"` — square, transparent background, and readable in
	 * whatever text colour the consuming element sets, exactly like every other icon in this file.
	 *
	 * @since 2.0.2
	 * @type {Object<string, string>}
	 */
	var GLYPH_SVG = {
		warehouse: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
			'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' +
			'<path d="M18 21V10a1 1 0 0 0-1-1H7a1 1 0 0 0-1 1v11"/>' +
			'<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8a2 2 0 0 1 1.132-1.803l7.95-3.974a2 2 0 0 1 ' +
			'1.837 0l7.948 3.974A2 2 0 0 1 22 8z"/>' +
			'<path d="M6 13h12"/>' +
			'<path d="M6 17h12"/>' +
			'</svg>',
		'package': '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
			'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' +
			'<path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 ' +
			'4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z"/>' +
			'<path d="M12 22V12"/>' +
			'<polyline points="3.29 7 12 12 20.71 7"/>' +
			'<path d="m7.5 4.27 9 5.15"/>' +
			'</svg>'
	};

	/**
	 * The glyph key {@see pointGlyphMarkup} falls back to for every type unless a plugin says
	 * otherwise (issue #195) — a carrier's type CODE (`PVZ`, `POSTAMAT`, whatever a carrier
	 * invents) is arbitrary domain vocabulary, and sniffing it for a substring like
	 * "POSTAMAT"/"LOCKER"/"TERMINAL" is exactly the kind of guess over someone else's naming
	 * this framework refuses to make (mirrors the file docblock's "framework owns mechanism,
	 * plugin owns domain" line). Every type reads as a staffed pickup point unless
	 * `Pickup_Handler`'s `woodev_pickup_map_point_glyphs` filter names it otherwise.
	 *
	 * @since 2.0.2
	 * @type {string}
	 */
	var DEFAULT_GLYPH = 'warehouse';

	/**
	 * @type {number} minimum number of known point types before the filter badge shows a NUMBER at
	 * all — see the file docblock's "THE BADGE'S 3+ RULE" note (D2). Below this, `.is-filtered` on
	 * the toggle carries the whole "something is filtered" signal by itself.
	 */
	var FILTER_BADGE_MIN_TYPES = 3;

	/**
	 * A single detached element reused by {@see decodeForTitle} — same technique, same
	 * once-created/never-attached lifetime as `pickup-geo.js`'s own `decodeEl`. `null` outside a
	 * DOM environment; `decodeForTitle()` degrades to returning its input unchanged rather than
	 * throwing.
	 *
	 * @type {HTMLElement|null}
	 */
	var titleDecodeEl = ( 'undefined' !== typeof document ) ? document.createElement( 'div' ) : null;

	// -------------------------------------------------------------------------
	// Small pure helpers
	// -------------------------------------------------------------------------

	/**
	 * Reads an i18n string off the config — empty string when absent/blank,
	 * NEVER a JS-side hardcoded default. See the file docblock's I1 note.
	 *
	 * @param {Object} config
	 * @param {string} key
	 * @returns {string}
	 */
	function text( config, key ) {
		var i18n = ( config && config.i18n ) || {};

		return 'string' === typeof i18n[ key ] && i18n[ key ].length > 0 ? i18n[ key ] : '';
	}

	/**
	 * Returns `value` when it is a non-empty-worth-rendering string, `''`
	 * otherwise — the guard every "write this ALREADY-escaped point field
	 * into innerHTML" call below shares.
	 *
	 * @param {*} value
	 * @returns {string}
	 */
	function fieldValue( value ) {
		return 'string' === typeof value ? value : '';
	}

	/**
	 * Decodes HTML entities in an already-escaped point field for use in a PLAIN-TEXT ATTRIBUTE
	 * (`title`) — `innerHTML`, this file's usual write target for these fields (see the file
	 * docblock), is what actually decodes an entity; `setAttribute()` never re-parses its
	 * argument as markup, so writing the raw escaped string straight into `title` would show the
	 * customer a literal `&quot;` in a tooltip instead of `"`. `pickup-geo.js` has the identical
	 * round-trip in its own `decodeEntities()`, but that helper is module-private there (never
	 * part of the `WoodevPickupGeo` export), so this is a small local duplicate for the one place
	 * this file needs it.
	 *
	 * @param {*} value
	 * @returns {string}
	 */
	function decodeForTitle( value ) {
		var raw = fieldValue( value );

		if ( '' === raw || ! titleDecodeEl ) {
			return raw;
		}

		titleDecodeEl.innerHTML = raw; // eslint-disable-line -- server-escaped; read back via textContent below.

		return titleDecodeEl.textContent;
	}

	/**
	 * Removes every child of `el` — the shared "fully rebuild this subtree"
	 * primitive every render function below uses, so a re-render (a new
	 * viewport, a tab switch) never leaves a stale node from the previous
	 * pass behind.
	 *
	 * @param {HTMLElement} el
	 * @returns {void}
	 */
	function empty( el ) {
		while ( el.firstChild ) {
			el.removeChild( el.firstChild );
		}
	}

	/**
	 * Builds one card section: an i18n title over its content, separated from the section above
	 * it by a rule (spec V-12).
	 *
	 * Replaces the previous inline label-then-value row, which ran every detail together as one
	 * unbroken block of small text — the operator's whole complaint about the card ("сейчас всё
	 * одним сплошным текстом, всё ужато"). Both references give each fact its own titled block.
	 *
	 * The escaping split from the file docblock lives here, in one place: `title` is an i18n
	 * string — plain, unescaped, `textContent` — while `content` is an element the caller has
	 * already built from ALREADY-escaped point fields.
	 *
	 * @since 2.0.2
	 * @param {string}      title   i18n label (unescaped; written via textContent).
	 * @param {HTMLElement} content the section's body element.
	 * @returns {HTMLElement}
	 */
	function cardSection( title, content ) {
		var section = document.createElement( 'div' );
		section.className = 'woodev-pickup-card__section';

		var titleEl = document.createElement( 'div' );
		titleEl.className = 'woodev-pickup-card__section-title';
		titleEl.textContent = title;

		content.className = 'woodev-pickup-card__section-content ' + content.className;

		section.appendChild( titleEl );
		section.appendChild( content );

		return section;
	}

	/**
	 * Wraps ALREADY-escaped point-field HTML in a plain element, for {@see cardSection}'s content.
	 *
	 * @since 2.0.2
	 * @param {string} cls  modifier class for the value element.
	 * @param {string} html already-escaped point field.
	 * @returns {HTMLElement}
	 */
	function cardValue( cls, html ) {
		var el = document.createElement( 'div' );
		el.className = cls;
		el.innerHTML = html; // eslint-disable-line -- server-escaped, see file docblock.

		return el;
	}

	/**
	 * Builds a chip-list container for a set of already-escaped point-field strings — shared by
	 * the "Способы оплаты" and "Услуги" sections (issue #200: payment methods used to render as
	 * a bare `', '`-joined string while services next to it were already chips — "два разных
	 * языка для двух однотипных списков", the operator's own words). Reuses services' EXISTING
	 * markup/classes rather than adding a second near-identical pair, per the issue's own
	 * instruction — `.woodev-pickup-card__services`/`__service` predate this reuse but renaming
	 * them for one more caller would only be CSS/test churn with no behavioural upside, so both
	 * lists share the same two classes verbatim.
	 *
	 * @since 2.0.2
	 * @param {string[]} items already-escaped point-field strings (`payment_methods`, `services`).
	 * @returns {HTMLElement}
	 */
	function buildChipList( items ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'woodev-pickup-card__services';

		items.forEach( function( item ) {
			var chip = document.createElement( 'span' );
			chip.className = 'woodev-pickup-card__service';
			chip.innerHTML = fieldValue( item ); // eslint-disable-line -- server-escaped, see file docblock.
			wrap.appendChild( chip );
		} );

		return wrap;
	}

	/**
	 * Builds the card's opening-hours block from the server's display rows, or null when there
	 * are none worth drawing.
	 *
	 * @since 2.0.2
	 * @param {*} rows `point.schedule_rows`: `[ { days, hours } ]`, both ALREADY escaped.
	 * @returns {HTMLElement|null} the `.woodev-pickup-card__worktime` container, or null.
	 */
	function buildScheduleRows( rows ) {
		if ( ! Array.isArray( rows ) ) {
			return null;
		}

		var wrap = document.createElement( 'div' );
		wrap.className = 'woodev-pickup-card__worktime';

		rows.forEach( function( row ) {
			var days = row && fieldValue( row.days );
			var hours = row && fieldValue( row.hours );

			if ( ! days || ! hours ) {
				return;
			}

			var line = document.createElement( 'div' );
			line.className = 'woodev-pickup-card__worktime-row';

			var daysEl = document.createElement( 'span' );
			daysEl.className = 'woodev-pickup-card__worktime-days';
			daysEl.innerHTML = days; // eslint-disable-line -- server-escaped, see file docblock.

			var hoursEl = document.createElement( 'span' );
			hoursEl.className = 'woodev-pickup-card__worktime-hours';
			hoursEl.innerHTML = hours; // eslint-disable-line -- server-escaped, see file docblock.

			line.appendChild( daysEl );
			line.appendChild( hoursEl );
			wrap.appendChild( line );
		} );

		return wrap.childNodes.length > 0 ? wrap : null;
	}

	// -------------------------------------------------------------------------
	// Opening-hours hint — an info button + tooltip beside the section heading (#152)
	// -------------------------------------------------------------------------

	/** @type {number} counter behind the unique `id` each tooltip needs for `aria-describedby`. */
	var hoursTipSeq = 0;

	/**
	 * The one tooltip currently shown, as `{ hide }`, or null. At most one is ever open: a card
	 * renders one hours block, and {@see hideHoursTip} is also how a re-render, a closing card and
	 * `destroy()` dismiss a tooltip whose button is about to leave the DOM (no `mouseleave`/`blur`
	 * ever fires on a removed element, so without this the tooltip would be stranded in the stage).
	 *
	 * @since 2.0.2
	 * @type {{hide: function(): void}|null}
	 */
	var activeHoursTip = null;

	/**
	 * Hides the open opening-hours tooltip, if any.
	 *
	 * @since 2.0.2
	 * @returns {void}
	 */
	function hideHoursTip() {
		if ( activeHoursTip ) {
			activeHoursTip.hide();
		}
	}

	/**
	 * Adds an info button to a card section's heading, with a tooltip saying the hours are in the
	 * point's own time zone (by design they are never converted to the buyer's — #152). A no-op when
	 * the `workTimeNote` i18n string is blank, like every other label here.
	 *
	 * WHERE THE TOOLTIP LIVES: the card (`overflow: auto`) and its body (`overflow-y: auto`) would
	 * clip it, and `position: fixed` is no way out — it resolves against `.woodev-modal__content`'s
	 * centring `transform` (see the stage's own note in pickup.css). So while shown it sits in the
	 * STAGE (the positioning context, `overflow: hidden` only at the dialog's edge) at coordinates
	 * measured from the button; while hidden it rests inside the section, so the `id` its
	 * `aria-describedby` points at is always in the document. It is a sibling of the heading, never a
	 * child, so the heading's `textContent` stays exactly the i18n label.
	 *
	 * Shown on hover and focus, toggled (pinned) by a click or tap, dismissed by Escape — caught on
	 * `window` in the CAPTURE phase, which runs before `WoodevModal`'s own capture listener on
	 * `document`, so Escape closes the tooltip and not the whole dialog — by an outside click, by a
	 * scroll, and by {@see hideHoursTip}.
	 *
	 * @since 2.0.2
	 * @param {Object}      config  the pickup config (`i18n`).
	 * @param {HTMLElement} section a section built by {@see cardSection}.
	 * @returns {void}
	 */
	function addHoursTip( config, section ) {
		var note = text( config, 'workTimeNote' );
		var heading = section.querySelector( '.woodev-pickup-card__section-title' );

		if ( ! note || ! heading ) {
			return;
		}

		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'woodev-pickup-card__tip-toggle';
		button.setAttribute( 'aria-label', text( config, 'workTime' ) );
		button.innerHTML = INFO_ICON_SVG;

		var tip = document.createElement( 'div' );
		tip.id = 'woodev-pickup-tip-' + ( ++hoursTipSeq );
		tip.className = 'woodev-pickup-tip';
		tip.setAttribute( 'role', 'tooltip' );
		tip.textContent = note;
		tip.hidden = true;
		button.setAttribute( 'aria-describedby', tip.id );

		var stage = null;
		var visible = false;
		var pinned = false;
		var handle = { hide: hide };

		function onKeydown( event ) {
			if ( 'Escape' === event.key || 'Esc' === event.key || 27 === event.keyCode ) {
				event.stopPropagation(); // Before the modal's capture listener: dismiss the tip, not the dialog.
				hide();
			}
		}

		function onOutsideClick( event ) {
			if ( event.target !== button && ! button.contains( event.target ) ) {
				hide();
			}
		}

		function place() {
			var stageRect = stage.getBoundingClientRect();
			var buttonRect = button.getBoundingClientRect();
			var width = tip.offsetWidth;
			var height = tip.offsetHeight;
			var left = Math.max( 8, Math.min( buttonRect.left - stageRect.left, stageRect.width - width - 8 ) );
			var top = buttonRect.bottom - stageRect.top + 6;

			// No room below: flip above the button, when that fits.
			if ( top + height > stageRect.height - 8 && buttonRect.top - stageRect.top - height - 6 >= 8 ) {
				top = buttonRect.top - stageRect.top - height - 6;
			}

			tip.style.left = left + 'px';
			tip.style.top = top + 'px';
		}

		function show() {
			if ( visible ) {
				return;
			}

			var host = button.closest( '.woodev-pickup-stage' );

			if ( ! host ) {
				return;
			}

			hideHoursTip();

			stage = host;
			stage.appendChild( tip );
			tip.hidden = false;
			place();

			visible = true;
			activeHoursTip = handle;
			window.addEventListener( 'keydown', onKeydown, true );
			document.addEventListener( 'click', onOutsideClick, true );
			stage.addEventListener( 'scroll', hide, true );
		}

		function hide() {
			if ( ! visible ) {
				return;
			}

			visible = false;
			pinned = false;
			tip.hidden = true;
			section.appendChild( tip ); // Back home, so `aria-describedby` keeps resolving.
			window.removeEventListener( 'keydown', onKeydown, true );
			document.removeEventListener( 'click', onOutsideClick, true );
			stage.removeEventListener( 'scroll', hide, true );

			if ( activeHoursTip === handle ) {
				activeHoursTip = null;
			}
		}

		button.addEventListener( 'mouseenter', show );
		button.addEventListener( 'focus', show );
		button.addEventListener( 'mouseleave', function() {
			if ( ! pinned ) {
				hide();
			}
		} );
		button.addEventListener( 'blur', hide );

		// A tap (touch has no hover) or a click pins the tooltip open; the next one closes it.
		button.addEventListener( 'click', function() {
			if ( pinned ) {
				hide();

				return;
			}

			show();
			pinned = visible;
		} );

		heading.appendChild( button );
		section.appendChild( tip );
	}

	// -------------------------------------------------------------------------
	// Accent colour — CSSOM only, see the file docblock
	// -------------------------------------------------------------------------

	/**
	 * Sets the three accent CSS custom properties on `root`, through the CSSOM
	 * (`style.setProperty`) — never a generated `<style>` block, never a
	 * string-built `style=` attribute (D-15). Re-validates every one of
	 * `config.accentColor`/`accentFillColor`/`accentContrastColor` client-side via
	 * `pickup-geo.js`'s `safeColor()` even though the server already sanitised them: a
	 * filter returning garbage bypasses the server check, and this client check is not
	 * authoritative on its own either — both layers are deliberate.
	 *
	 * `accentFillColor`/`accentContrastColor` (issue #203) split the brand colour
	 * (`--woodev-pickup-accent`, identity — markers, outlines, focus ring, the selected-row
	 * bar) from the surface a filled CTA/badge/chip draws TEXT on
	 * (`--woodev-pickup-accent-fill` + `--woodev-pickup-accent-contrast`). The darken/WCAG
	 * derivation itself runs ONCE, server-side (`Pickup_Handler::resolve_accent_fill_color()`
	 * / `resolve_accent_contrast_color()`) and ships here as literal hex values — this
	 * function does NOT recompute it. `contrastFor()` (below, still exported and tested) is
	 * a DIFFERENT, still-valid decision (identity contrast, a two-way luminance-crossover
	 * comparison) and is deliberately not called here any more; it answers "which of
	 * black/white reads better on this colour", not "does white clear an actual 4.5:1 ratio",
	 * which is what the fill needs. {@see DEFAULT_ACCENT_FILL}/{@see DEFAULT_ACCENT_CONTRAST}
	 * are pinned LITERALS, not a client-side fallback computation, for the same
	 * no-mirrored-evaluator reason.
	 *
	 * THE HOST MUST BE THE STAGE, NOT THE PANELS ELEMENT (issue #212). Custom properties
	 * only reach DESCENDANTS, and five pickup surfaces are SIBLINGS of
	 * `.woodev-pickup-panels` under `.woodev-pickup-stage`, not children of it: the sidebar
	 * toggle strip, the zoom control, the busy overlay's spinner, the message strip, and —
	 * via ymaps' own controls pane inside `.woodev-pickup-map` — the whole search/filter bar.
	 * Every rule in `pickup.css` is written `var( --woodev-pickup-accent-fill, #047a9b )`, so
	 * a surface outside the host does not break: it silently falls back to the LITERAL. That
	 * literal is `#06aedd` darkened 30%, i.e. numerically identical to what the default accent
	 * derives to — which is why hosting on the panels element looked correct for as long as
	 * the accent stayed `#06aedd`, and showed a teal filter badge and a teal toggle strip on a
	 * yellow-accented map the first time a merchant colour was rig-tested. The literals stay
	 * in the CSS on purpose: they are what paints before this function runs at all.
	 *
	 * @param {HTMLElement} root the accent host — `.woodev-pickup-stage`, see above.
	 * @param {Object}      config
	 * @returns {void}
	 */
	function applyAccentColor( root, config ) {
		if ( ! geo ) {
			return;
		}

		var accent = geo.safeColor( config && config.accentColor, DEFAULT_ACCENT );
		var fill = geo.safeColor( config && config.accentFillColor, DEFAULT_ACCENT_FILL );
		var contrast = geo.safeColor( config && config.accentContrastColor, DEFAULT_ACCENT_CONTRAST );

		root.style.setProperty( '--woodev-pickup-accent', accent );
		root.style.setProperty( '--woodev-pickup-accent-fill', fill );
		root.style.setProperty( '--woodev-pickup-accent-contrast', contrast );
	}

	// -------------------------------------------------------------------------
	// List panel
	// -------------------------------------------------------------------------

	/**
	 * Orders `groups` for display: by ascending distance from `anchor` when
	 * one is set, otherwise left in the caller's own order (see the file
	 * docblock's "SORTING HAS ONE RULE" note) — never mutates its argument.
	 *
	 * @param {Array}      groups
	 * @param {number[]|null} anchor
	 * @returns {Array}
	 */
	function orderGroups( groups, anchor ) {
		if ( ! anchor ) {
			return groups.slice();
		}

		return groups
			.map( function( g, index ) {
				return { group: g, index: index, distance: geo.distanceMeters( anchor, [ g.lat, g.lng ] ) };
			} )
			.sort( function( a, b ) {
				return a.distance - b.distance || a.index - b.index;
			} )
			.map( function( ranked ) {
				return ranked.group;
			} );
	}

	/**
	 * The framework-owned glyph markup for a point's type, for the sidebar list row and the
	 * point card's chip (issue #195, replacing the old `pointIconUrl()` this function used to
	 * be) — ALWAYS returns something renderable, never `''`. `config.pointIcons` (a
	 * plugin-supplied MARKER url) is deliberately never read here any more: that map drives
	 * the MAP's own pins (map furniture, spec V-9) and stays exactly that; this surface is a
	 * SEPARATE contract, `config.pointGlyphs` (`Pickup_Handler::normalized_point_glyphs()`).
	 *
	 * `pointGlyphs[ code ].markup`, when present, is ALREADY sanitised server-side
	 * ({@see wp_kses()} on the PHP side) and is written via `innerHTML` verbatim by this
	 * function's two callers — same discipline as every other server-escaped field this file
	 * writes (see the file docblock's escaping rule). `pointGlyphs[ code ].glyph` selects the
	 * framework's OTHER built-in ({@see GLYPH_SVG}) instead. A type with no override, or whose
	 * override the server dropped as unsafe/unusable, falls back to {@see DEFAULT_GLYPH} —
	 * never a guess at the carrier's own type-code vocabulary.
	 *
	 * @since 2.0.2
	 * @param {Object} config
	 * @param {Object} point
	 * @returns {string} SVG markup, safe to assign to `innerHTML` as-is.
	 */
	function pointGlyphMarkup( config, point ) {
		var code = ( point && point.type && point.type.code ) || '';
		var glyphs = ( config && config.pointGlyphs ) || {};
		var override = Object.prototype.hasOwnProperty.call( glyphs, code ) ? glyphs[ code ] : null;

		if ( override && 'string' === typeof override.markup && override.markup.length > 0 ) {
			return override.markup;
		}

		var key = ( override && 'string' === typeof override.glyph && override.glyph.length > 0 )
			? override.glyph
			: DEFAULT_GLYPH;

		return GLYPH_SVG[ key ] || GLYPH_SVG[ DEFAULT_GLYPH ];
	}

	/**
	 * Whether `point` currently PASSES the type filter (round 3 coordinator fix — "the filter
	 * applies to the map but not to the sidebar list"). The map provider filters by GROUP — a
	 * group's type is its first point's type, per `map-provider-yandex.js`'s own contract — so a
	 * co-located group holding, say, a PVZ and a postomat correctly stays on the map once its type
	 * is unchecked (the group still has a visible PVZ), but the individual EXCLUDED point inside it
	 * must stop being offered here — that is point-level filtering, and the panels are the only
	 * place that renders individual points, so it lives here rather than in the provider.
	 *
	 * A point whose type carries no code, or whose code the filter has never heard of (no
	 * `setTypes()` call ever reported it), passes by default — there is nothing to filter it BY,
	 * and refusing to show it would be a bug of its own (an unfilterable point silently vanishing).
	 *
	 * @since 2.0.2
	 * @param {Panels} self
	 * @param {Object} point
	 * @returns {boolean}
	 */
	function pointPassesFilter( self, point ) {
		var code = point && point.type && point.type.code;

		if ( ! code || ! Object.prototype.hasOwnProperty.call( self._filterSelected, code ) ) {
			return true;
		}

		return Boolean( self._filterSelected[ code ] );
	}

	/**
	 * The SUBSET of `group.points` currently passing the type filter — see {@see pointPassesFilter}.
	 * Used both by the list ({@see buildListItem}/{@see renderListBody}: a group with zero visible
	 * points renders no row at all) and by the card's tab bar ({@see buildTabs}: no tab for an
	 * excluded point). Never mutates `group.points` itself.
	 *
	 * @since 2.0.2
	 * @param {Panels} self
	 * @param {Object} group
	 * @returns {Array}
	 */
	function filterGroupPoints( self, group ) {
		return group.points.filter( function( point ) {
			return pointPassesFilter( self, point );
		} );
	}

	/**
	 * Builds one list row for a single-point group (spec V-11): the framework's own type glyph
	 * (issue #195 — ALWAYS rendered now, see {@see pointGlyphMarkup}), address in bold,
	 * name/description as the muted subtitle, and — when an anchor is set — the formatted
	 * distance. Icon, then address, then name is the order the spec asks for: the address is
	 * what the customer scans the list FOR, the name/description is secondary detail.
	 * `short_address`/`address`/`name` are already-escaped point fields (see the file
	 * docblock) and are written via `innerHTML` here, same as everywhere else in this file; the
	 * `title` attributes carry the DECODED text instead (see {@see decodeForTitle}) because an
	 * HTML attribute value is never re-parsed as markup the way `innerHTML` is, so the raw
	 * escaped string would show literal entities on hover.
	 *
	 * @param {Object}        point
	 * @param {number[]|null} anchor
	 * @param {Object}        group
	 * @param {Object}        config
	 * @returns {HTMLElement}
	 */
	function buildSinglePointRow( point, anchor, group, config ) {
		var wrap = document.createDocumentFragment();

		var icon = document.createElement( 'span' );
		icon.className = 'woodev-pickup-list__icon';
		icon.setAttribute( 'aria-hidden', 'true' );
		icon.innerHTML = pointGlyphMarkup( config, point ); // eslint-disable-line -- framework constant or server-sanitised markup, see pointGlyphMarkup's own docblock.
		wrap.appendChild( icon );

		// Issue #263: this used to read `fieldValue( point.short_address ) || fieldValue(
		// point.address )`. The fallback moved to the boundary
		// ({@see \Woodev\Framework\Shipping\Pickup\Pickup_Point::from_array()}) and is gone from
		// here deliberately — while it lived at the display sites, the SEARCH row two functions
		// down did not have it, and a carrier sending no short form rendered a row with no
		// address at all. Do not re-add it: a fallback repeated per display site is exactly the
		// shape that drifts.
		var addressEl = document.createElement( 'span' );
		addressEl.className = 'woodev-pickup-list__address';
		addressEl.innerHTML = fieldValue( point.short_address ); // eslint-disable-line -- server-escaped.
		addressEl.setAttribute( 'title', decodeForTitle( point.address ) );
		wrap.appendChild( addressEl );

		var nameEl = document.createElement( 'span' );
		nameEl.className = 'woodev-pickup-list__name';
		nameEl.innerHTML = fieldValue( point.name ); // eslint-disable-line -- server-escaped.
		nameEl.setAttribute( 'title', decodeForTitle( point.name ) );
		wrap.appendChild( nameEl );

		if ( anchor ) {
			var meters = geo.distanceMeters( anchor, [ group.lat, group.lng ] );
			var distanceEl = document.createElement( 'span' );
			distanceEl.className = 'woodev-pickup-list__distance';
			distanceEl.textContent = geo.formatDistance( meters, config );
			wrap.appendChild( distanceEl );
		}

		return wrap;
	}

	/**
	 * Builds one list item for a group: a single clickable row for a
	 * single-point group, or one clickable sub-row per point for a
	 * co-located group — each opens the CARD on the point it represents
	 * (never always the first), which is what a click on the second point of
	 * a shared row has to do (see the file docblock's tab-bar note).
	 *
	 * `group.key`/`point.id` are identity tokens, assigned via the DOM
	 * property API (`dataset`), never concatenated into an HTML string —
	 * they are never "display text" and so the point-field escaping rule
	 * does not apply to them (mirrors `map-provider-yandex.js`'s own note
	 * that `point.id` is deliberately never rendered).
	 *
	 * Round 3 (coordinator fix): renders only the points that PASS the type filter (see
	 * {@see filterGroupPoints}) — never `group.points` directly. The caller
	 * ({@see renderListBody}) already guarantees at least one point survives the filter before
	 * calling this, so `points[ 0 ]` below is always defined; whether the SHAPE is "one row" or
	 * "one sub-row per point" now depends on the SURVIVING count, not the group's raw point count
	 * — a co-located group reduced to exactly one visible point renders as a plain single row, not
	 * a one-item sub-row list.
	 *
	 * @param {Panels} self
	 * @param {Object} group
	 * @returns {HTMLElement}
	 */
	function buildListItem( self, group ) {
		var item = document.createElement( 'div' );
		item.className = 'woodev-pickup-list__item';
		item.dataset.groupKey = group.key;

		var anchor = self._anchor;
		var points = filterGroupPoints( self, group );

		/*
		 * "Selected" lives HERE and in the CTA's label — never as a third marker state on the
		 * map. The plugin-facing icon contract is exactly two images per type
		 * (`pointIcons: { typeCode: { default, active } }`); a third would oblige every plugin
		 * to draw one for every point type, a breaking change to an outward contract for a
		 * nuance this row already carries permanently. On the map, `active` means FOCUSED.
		 */
		var selectedId = self._selectedId;

		if ( points.length > 1 ) {
			points.forEach( function( point ) {
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.className = 'woodev-pickup-list__point'
					+ ( null !== selectedId && String( point.id ) === selectedId ? ' is-selected' : '' );
				button.dataset.pointId = String( point.id );
				if ( null !== selectedId && String( point.id ) === selectedId ) {
					button.setAttribute( 'aria-current', 'true' );
				}
				button.appendChild( buildSinglePointRow( point, anchor, group, self._config ) );
				button.addEventListener( 'click', function() {
					self.openCard( group, point.id, 'list' );
				} );
				item.appendChild( button );
			} );

			return item;
		}

		var onlyPoint = points[ 0 ];
		item.appendChild( buildSinglePointRow( onlyPoint, anchor, group, self._config ) );

		// A single-point row stays a `<div>` (the grid in `pickup.css` and the `:has()` selector
		// that tells it from a co-located group are written against it), so it is made a button
		// by hand: `role="button"` + `tabindex="0"` + Enter/Space below. Same pattern as the
		// co-located group's per-point rows just above, which ARE real `<button>`s — a listbox
		// would have contradicted them (an `option` cannot contain a button, and this list mixes
		// both shapes plus a toggle and empty/nothing-nearby states). `openCard` is the ONE
		// activation path: click and keyboard both call it with the same arguments.
		var activate = function() {
			self.openCard( group, onlyPoint.id, 'list' );
		};

		makeKeyboardButton( item, activate );
		item.addEventListener( 'click', activate );

		if ( null !== selectedId && String( onlyPoint.id ) === selectedId ) {
			item.classList.add( 'is-selected' );
			item.setAttribute( 'aria-current', 'true' );
		}

		return item;
	}

	/**
	 * Gives a non-button row native-button keyboard semantics while keeping its click path shared.
	 *
	 * @param {HTMLElement} item
	 * @param {Function}    activate
	 * @returns {void}
	 */
	function makeKeyboardButton( item, activate ) {
		item.setAttribute( 'role', 'button' );
		item.setAttribute( 'tabindex', '0' );
		item.addEventListener( 'keydown', function( event ) {
			// Only the row's own, unmodified initial key press is an activation.
			if ( event.target !== item || event.repeat || event.altKey || event.ctrlKey || event.metaKey ) {
				return;
			}

			if ( 'Enter' === event.key || ' ' === event.key || 'Spacebar' === event.key ) {
				// preventDefault stops Space from paging the dialog's scroll container.
				event.preventDefault();
				activate();
			}
		} );
	}

	/**
	 * Rebuilds the list body: the empty state, or up to {@see LIST_CAP}
	 * ordered items — never more, see the file docblock.
	 *
	 * Round 3 (coordinator fix): a group with ZERO points passing the type filter
	 * ({@see filterGroupPoints}) renders NO row at all — filtered before capping, so a run of
	 * excluded groups never squeezes a visible one out of the {@see LIST_CAP} window. This can
	 * never make the WHOLE list empty on its own — the last selected type can never be unchecked
	 * (see the file docblock's "THE TYPE FILTER" note), so at least one type, and therefore at
	 * least one point somewhere in `self._groups`, always survives — which is why this function
	 * still only shows `emptyInView` for the pre-existing "nothing in the viewport at all" case
	 * below, never a second "everything got filtered" state that cannot occur.
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function renderListBody( self ) {
		empty( self._listBodyEl );

		if ( 0 === self._groups.length ) {
			var emptyEl = document.createElement( 'div' );
			emptyEl.className = 'woodev-pickup-list__empty';
			emptyEl.textContent = text( self._config, 'emptyInView' );
			self._listBodyEl.appendChild( emptyEl );

			return;
		}

		var ordered = orderGroups( self._groups, self._anchor );
		var visible = ordered.filter( function( group ) {
			return filterGroupPoints( self, group ).length > 0;
		} );
		var capped = visible.slice( 0, LIST_CAP );

		capped.forEach( function( group ) {
			self._listBodyEl.appendChild( buildListItem( self, group ) );
		} );
	}

	/**
	 * Rebuilds the list panel's body from current state. A thin alias today — kept as its own
	 * function (rather than inlined at each of its three call sites: `render()`, `setAnchor()`,
	 * `setVisible()`) because it used to also rebuild the header (Task 7, spec V-11, deleted
	 * that half outright: no reference has one, and it stated something the customer could
	 * already see). The search view (Task 11) does not hook in here — it lives in its own
	 * detached `SearchControl` layout, not inside the list panel this function rebuilds.
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function renderList( self ) {
		renderListBody( self );
	}

	// -------------------------------------------------------------------------
	// Search view (Task 15, D-6)
	// -------------------------------------------------------------------------

	/**
	 * Builds one clickable row for a matching POOL point in the search
	 * results: name and short address, both written via `innerHTML` — these
	 * are the same already-`esc_html()`-escaped point fields the list panel
	 * renders, not new/untrusted strings. Clicking emits `searchPointPicked`
	 * with the point's id, so the caller can open its card the same way a
	 * list-row click does, then closes the results box (round 2, D1e — see
	 * {@see Panels.prototype.hideSearchResults}).
	 *
	 * @param {Panels} self
	 * @param {Object} point
	 * @returns {HTMLElement}
	 */
	function buildSearchPointItem( self, point ) {
		var item = document.createElement( 'div' );
		item.className = 'woodev-pickup-search__item woodev-pickup-search__item--point';
		item.dataset.pointId = String( point.id );
		var keyboardActivation = false;
		makeKeyboardButton( item, function() {
			keyboardActivation = true;
			try {
				item.click();
			} finally {
				keyboardActivation = false;
			}
		} );

		// ADDRESS FIRST, NAME SECOND (issue #263, operator decision 11.08.2026). The
		// old order put the name on top and, because this row read `short_address`
		// with no fallback while the sidebar row two functions up read
		// `short_address || address`, a carrier that sends no short form (live
		// Yandex) produced an EMPTY address line — five results for one street, all
		// reading «5 Post (Пятерочка)», impossible to tell apart. The fallback is
		// gone from both rows now; `short_address` is derived from `address` at the
		// boundary instead ({@see \Woodev\Framework\Shipping\Pickup\Pickup_Point::from_array()}),
		// so this row can read the one field and trust it.
		//
		// The address is the primary line because it is what distinguishes one
		// result from another — a chain's points share a name by definition. The
		// name stays, smaller and muted underneath (see `pickup.css`), because it
		// is what the customer recognises once the address has told them which
		// point this is.
		var addressEl = document.createElement( 'span' );
		addressEl.className = 'woodev-pickup-search__address';
		addressEl.innerHTML = fieldValue( point.short_address ); // eslint-disable-line -- server-escaped.

		var nameEl = document.createElement( 'span' );
		nameEl.className = 'woodev-pickup-search__name';
		nameEl.innerHTML = fieldValue( point.name ); // eslint-disable-line -- server-escaped, see file docblock.

		item.appendChild( addressEl );

		// TYPE CHIP (issue #181): inside the «points» section a ПВЗ and a postamat read the same,
		// and for the customer the difference is real (fitting, card payment, parcel size). The
		// label is the point's own `type.label` — the very string the co-located card's tabs fall
		// back to — server-escaped like every other point field, so `innerHTML` as above. A point
		// with no type (or an empty label) simply gets no chip. ADDRESS rows never do: a geocoder
		// suggestion carries no coordinates, so nothing can say what it is until it is resolved.
		var typeLabel = ( point.type && 'string' === typeof point.type.label ) ? point.type.label : '';

		if ( '' !== typeLabel ) {
			var typeEl = document.createElement( 'span' );
			typeEl.className = 'woodev-pickup-search__type';
			typeEl.innerHTML = typeLabel; // eslint-disable-line -- server-escaped, see file docblock.
			item.appendChild( typeEl );
		}

		item.appendChild( nameEl );

		item.addEventListener( 'click', function() {
			var viaKeyboard = keyboardActivation;
			var cardWasShown = self._stage.classList.contains( 'is-card' );

			// Browsers focus tabindex rows on pointer down; carry the activation source explicitly.
			// openCard() reads this synchronously so only keyboard picks move focus into the card.
			self._searchPickViaKeyboard = viaKeyboard;
			try {
				self._emit( 'searchPointPicked', point.id );
			} finally {
				self._searchPickViaKeyboard = false;
			}

			// Round 2, D1e: a pick closes the results box — it must not linger over the map once
			// the customer has already told this file which point they mean.
			self.hideSearchResults();

			// The activated row is removed above. Return a keyboard pick to the surviving input
			// when it re-points an already open card or no listener opened one. A newly opened card
			// has already received focus in openCard().
			if ( viaKeyboard && ( cardWasShown || ! self._stage.classList.contains( 'is-card' ) ) ) {
				restoreSearchFocus( self );
			}
		} );

		return item;
	}

	/**
	 * Builds one clickable row for a geocoder address suggestion:
	 * `address.displayName`, written via `textContent` — UNLIKE a point
	 * field, this string arrives at runtime from a third-party geocoder and
	 * is NOT pre-escaped, so `innerHTML` here would open exactly the markup
	 * hole the file docblock's escaping rule exists to prevent (see the
	 * "THE SEARCH VIEW" note). Clicking emits `searchAddressPicked` with
	 * `index` — the position in the caller's OWN results array — never the
	 * address object itself, since the caller (Task 12) is the one holding
	 * that array and resolving it — then closes the results box (round 2,
	 * D1e — see {@see Panels.prototype.hideSearchResults}), same as a point
	 * pick above.
	 *
	 * @param {Panels} self
	 * @param {Object} address `{ displayName, ... }`, untrusted geocoder shape.
	 * @param {number} index
	 * @returns {HTMLElement}
	 */
	function buildSearchAddressItem( self, address, index ) {
		var item = document.createElement( 'div' );
		item.className = 'woodev-pickup-search__item woodev-pickup-search__item--address';
		item.dataset.index = String( index );
		var keyboardActivation = false;
		makeKeyboardButton( item, function() {
			keyboardActivation = true;
			try {
				item.click();
			} finally {
				keyboardActivation = false;
			}
		} );

		var nameEl = document.createElement( 'span' );
		nameEl.className = 'woodev-pickup-search__display-name';
		nameEl.textContent = ( address && 'string' === typeof address.displayName ) ? address.displayName : '';

		item.appendChild( nameEl );

		item.addEventListener( 'click', function() {
			var viaKeyboard = keyboardActivation;

			self._emit( 'searchAddressPicked', index );

			// Round 2, D1e: same as a point pick, above — closes the box rather than leaving it
			// open over the map once the customer has picked one of its suggestions.
			self.hideSearchResults();
			if ( viaKeyboard ) {
				restoreSearchFocus( self );
			}
		} );

		return item;
	}

	/**
	 * Builds one search-results section — a heading plus its items — or
	 * returns `null` when `items` is empty, so a section with no results is
	 * OMITTED ENTIRELY rather than rendered as an empty heading (spec).
	 *
	 * @param {string}   modifier   BEM modifier, e.g. 'points' or 'addresses'.
	 * @param {string}   heading    i18n section label.
	 * @param {Array}    items
	 * @param {Function} buildItem  `function( item, index ): HTMLElement`.
	 * @returns {HTMLElement|null}
	 */
	function buildSearchSection( modifier, heading, items, buildItem ) {
		if ( ! items || 0 === items.length ) {
			return null;
		}

		var section = document.createElement( 'div' );
		section.className = 'woodev-pickup-search__section woodev-pickup-search__section--' + modifier;

		var title = document.createElement( 'div' );
		title.className = 'woodev-pickup-search__section-title';
		title.textContent = heading;
		section.appendChild( title );

		items.forEach( function( item, index ) {
			section.appendChild( buildItem( item, index ) );
		} );

		return section;
	}

	// -------------------------------------------------------------------------
	// Point card
	// -------------------------------------------------------------------------

	/**
	 * Formats a GRAMS weight limit as kilograms with two decimals — matches
	 * `map-provider-yandex.js`'s own `formatWeightKg()` exactly, so the two
	 * places a weight limit can appear on screen never disagree. No unit
	 * suffix: the `maxWeight` i18n label is expected to carry it.
	 *
	 * @param {number} grams
	 * @returns {string}
	 */
	function formatWeightKg( grams ) {
		return ( grams / 1000 ).toFixed( 2 );
	}

	/**
	 * Builds the card's tab bar for a co-located group, or `null` when there is nothing to switch
	 * between — either a single-point group to begin with (D-4), or a co-located one reduced to a
	 * single VISIBLE point by the type filter (round 3 coordinator fix: a tab for an excluded
	 * point would let the customer switch straight back to the thing they just filtered out).
	 *
	 * LABEL RESOLUTION (issue #199 — replaces the old whole-group-falls-back-to-`name` rule):
	 * each VISIBLE point's BASE label is `point.point_short_name` when the domain supplied one,
	 * else `point.type.label` — the same division of responsibility as the rest of this file:
	 * the framework owns the card and therefore NUMBERS it (below); the domain owns naming. An
	 * EMPTY `point_short_name` falls back to `type.label` exactly like an ABSENT one — `||`, not
	 * `??`. This is the deliberate OPPOSITE of #192's `close` flag, where an explicit `false` is
	 * a real decision that must beat a `true` config default: a boolean's `false` is data, but a
	 * blank display string is never a meaningful "explicitly render nothing" the way it is for a
	 * flag — there is no such thing as a deliberately empty tab. It is the SAME choice this file
	 * already makes one screenful up for `short_address` falling back to `address`
	 * ({@see buildSinglePointRow}: `fieldValue( point.short_address ) || fieldValue( point.address )`),
	 * and the conclusion issue #193's point-icon-URL cascade reaches for the identical reason.
	 *
	 * NUMBERING (the framework's own half): base labels are grouped BY VALUE among the VISIBLE
	 * subset ONLY — never the whole group, and never influenced by a point the type filter has
	 * already hidden (round 3's own rule, unchanged by this round). A base label unique in that
	 * visible set renders bare — `ПВЗ` / `Постамат`, today's non-collision behaviour, untouched.
	 * A base label shared by 2+ visible points gets ' N' appended, N counted 1-based in
	 * `visibleIndexes` order AMONG ONLY the points sharing that label — so excluding one member
	 * of a same-label pair always renumbers the survivor back down (to bare, if it is alone now,
	 * or to ' 1'), never leaves a lone ' 2' with no ' 1' beside it on screen (the operator's own
	 * words: "«ПВЗ 2» без «ПВЗ 1» на экране будет выглядеть сломанным").
	 *
	 * ACCESSIBLE NAME: a numbered tab's visible text ("ПВЗ 2") does not by itself tell a
	 * screen-reader user what makes it different from its sibling the way it does a sighted one,
	 * who sees both tabs side by side. A NUMBERED tab (and ONLY a numbered one — a bare "ПВЗ" vs
	 * "Постамат" pair is already unambiguous, and overriding it too would be unrequested scope
	 * with no accessibility gain) therefore also gets `aria-label` set to the point's own
	 * (entity-decoded — {@see decodeForTitle}, the same plain-text-attribute rule this file
	 * already applies to `title`) `name` — the very string this tab used to show everyone
	 * visually before this fix, now reserved for assistive tech on exactly the tabs where the
	 * short label needs it.
	 *
	 * `index` in the click handler below is the point's REAL index into `group.points` (not its
	 * position among the visible subset) — `self._activeIndex` is that same indexing scheme
	 * everywhere else in this file (`openCard()`'s own point-id lookup, {@see renderCard}), so this
	 * function must not renumber it just because some points are hidden.
	 *
	 * @param {Panels} self
	 * @param {Object} group
	 * @returns {HTMLElement|null}
	 */
	function buildTabs( self, group ) {
		var visibleIndexes = [];

		group.points.forEach( function( point, index ) {
			if ( pointPassesFilter( self, point ) ) {
				visibleIndexes.push( index );
			}
		} );

		if ( visibleIndexes.length <= 1 ) {
			return null;
		}

		var baseLabels = visibleIndexes.map( function( index ) {
			var point = group.points[ index ];
			var typeLabel = ( point.type && 'string' === typeof point.type.label ) ? point.type.label : '';

			return fieldValue( point.point_short_name ) || typeLabel;
		} );

		var counts = {};

		baseLabels.forEach( function( label ) {
			counts[ label ] = ( counts[ label ] || 0 ) + 1;
		} );

		var ordinals = {};
		var labels = baseLabels.map( function( label ) {
			if ( counts[ label ] <= 1 ) {
				return label;
			}

			ordinals[ label ] = ( ordinals[ label ] || 0 ) + 1;

			return label + ' ' + ordinals[ label ];
		} );

		var tabs = document.createElement( 'div' );
		tabs.className = 'woodev-pickup-card__tabs';

		visibleIndexes.forEach( function( index, position ) {
			var point = group.points[ index ];
			var tab = document.createElement( 'button' );
			tab.type = 'button';
			tab.className = 'woodev-pickup-card__tab' + ( index === self._activeIndex ? ' is-active' : '' );
			tab.innerHTML = labels[ position ]; // eslint-disable-line -- server-escaped point field/framework label + a plain numeral, see this function's own docblock.

			if ( counts[ baseLabels[ position ] ] > 1 ) {
				tab.setAttribute( 'aria-label', decodeForTitle( point.name ) );
			}

			tab.addEventListener( 'click', function() {
				self._activeIndex = index;
				renderCard( self );

				// AND TELL THE MOUNT (#233). Switching tabs moves the card onto a DIFFERENT
				// POINT, which is exactly the event `cardOpened` exists to report — but this
				// handler used to only re-render, so the mount never learned. Under the viewport
				// strategy that meant the second tab's details were never fetched: it kept the
				// sparse listing's permissive-by-omission verdict forever, and its CTA stayed
				// live while the first tab's (correctly) went dead. Reported live on Pochta,
				// where a building holds an office and a parcel locker with different rules.
				//
				// `pickup-mount.js`'s docblock claimed tab switches already funnelled through
				// here. They did not — a FOSSIL claim of the same kind as the s56 gotcha
				// `built-on-both-sides-with-no-caller-in-the-middle`; that comment is corrected
				// in the same commit as this line.
				//
				// Origin `'tab'` (not `'list'`/`'marker'`) so the mount can skip the camera move:
				// every point in a co-located group shares one coordinate, so the camera is
				// already exactly where a focus would put it, and re-issuing one would re-enter
				// the s52 draw-vs-move race for no gain.
				self._emit( 'cardOpened', {
					group: group,
					pointId: point.id,
					origin: 'tab',
				} );
			} );
			tabs.appendChild( tab );
		} );

		return tabs;
	}

	/**
	 * Builds the card's header: a close control that ALWAYS renders (this is the customer's only
	 * way back to the list without dismissing the whole modal, spec §6 STATE 3) plus the icon chip
	 * (Task 15, spec V-12 — issue #195: now ALSO ALWAYS renders, via the SAME
	 * {@see pointGlyphMarkup} lookup the sidebar row uses, so both surfaces agree on what glyph
	 * a point's type gets) — both on a FIRST inner row, `.woodev-pickup-card__header-row` — and
	 * the tab bar (only for a co-located group;
	 * {@see buildTabs} returns `null` for a single-point one) on its OWN row below that, still
	 * inside `.woodev-pickup-card__header`.
	 *
	 * ROUND 4 (operator live-review): before this split, the chip, tabs, and close control all
	 * competed for ONE row, and a real type label ("Пункт выдачи заказов") did not fit inside a
	 * segmented-control button squeezed between the two — his own words: "текст «Пункт выдачи
	 * заказов» не помещается в кнопку". Giving the tab bar the header's FULL width on its own row
	 * fixes that; `.woodev-pickup-card__header-row` is the ONLY new class this round introduces —
	 * every existing class (`.woodev-pickup-card__chip`, `.woodev-pickup-card__close`,
	 * `.woodev-pickup-card__tabs`/`__tab`/`.is-active`) is unchanged, since the CSS agent is
	 * styling those directly. This function only restructures the DOM; it does not style anything
	 * itself — that stays the CSS agent's half.
	 *
	 * Named via the EXISTING `close` i18n key (the same one the modal shell's own close button
	 * already uses), not an invented one — see the file docblock's I1 note and the toggle button's
	 * own `aria-label` for the identical discipline.
	 *
	 * @param {Panels} self
	 * @param {Object} group
	 * @param {Object} point the point currently shown in the body (the active tab, if any).
	 * @returns {HTMLElement}
	 */
	function buildCardHeader( self, group, point ) {
		var header = document.createElement( 'div' );
		header.className = 'woodev-pickup-card__header';

		var headerRow = document.createElement( 'div' );
		headerRow.className = 'woodev-pickup-card__header-row';

		// Manager mode (#710): the way back is a LABELLED control, first in the row — «← К списку»
		// — rather than the ✕ below, which is not built at all here. The ✕ says «dismiss», and in a
		// permanent sidebar there is nothing to dismiss to, only the list this card sits over; a
		// manager wants the destination named. The glyph is decorative; `backToList` is both the
		// visible text and the accessible name. Same `closeCard()` as the ✕: the list stays open.
		if ( self._managerMode ) {
			var back = document.createElement( 'button' );
			back.type = 'button';
			back.className = 'woodev-pickup-card__back';

			var backGlyph = document.createElement( 'span' );
			backGlyph.className = 'woodev-pickup-card__back-glyph';
			backGlyph.setAttribute( 'aria-hidden', 'true' );
			backGlyph.textContent = '←'; // U+2190 LEFTWARDS ARROW.
			back.appendChild( backGlyph );

			var backLabel = document.createElement( 'span' );
			backLabel.className = 'woodev-pickup-card__back-label';
			backLabel.textContent = text( self._config, 'backToList' );
			back.appendChild( backLabel );

			back.addEventListener( 'click', function( event ) {
				self.closeCard( 0 === event.detail );
			} );
			headerRow.appendChild( back );
		}

		// The chip (spec V-12, issue #195: ALWAYS renders now). It shares {@see pointGlyphMarkup}
		// with the sidebar row builder rather than a second lookup, so both surfaces agree on
		// exactly which glyph a point's type gets.
		var chip = document.createElement( 'div' );
		chip.className = 'woodev-pickup-card__chip';
		chip.setAttribute( 'aria-hidden', 'true' );

		var chipIcon = document.createElement( 'span' );
		chipIcon.className = 'woodev-pickup-card__chip-icon';
		chipIcon.innerHTML = pointGlyphMarkup( self._config, point ); // eslint-disable-line -- framework constant or server-sanitised markup, see pointGlyphMarkup's own docblock.
		chip.appendChild( chipIcon );

		headerRow.appendChild( chip );

		if ( ! self._managerMode ) {
			var close = document.createElement( 'button' );
			close.type = 'button';
			close.className = 'woodev-pickup-card__close';
			close.setAttribute( 'aria-label', text( self._config, 'close' ) );
			close.textContent = '✕'; // decorative; aria-label carries the meaning (matches woodev-modal.js's close button).
			close.addEventListener( 'click', function( event ) {
				self.closeCard( 0 === event.detail );
			} );
			headerRow.appendChild( close );
		}

		header.appendChild( headerRow );

		// The tab bar (round 4) is now a SIBLING of the row above, not a child squeezed inside it
		// between the chip and the close button — see this function's own docblock.
		var tabs = buildTabs( self, group );

		if ( tabs ) {
			header.appendChild( tabs );
		}

		return header;
	}

	/**
	 * Builds the card body for one point: title, optional postal code, then one titled section
	 * per populated field, IN THIS FIXED ORDER (spec V-12) — Адрес (with "how to get there" as a
	 * `<details>` inside it, not its own section), Способы оплаты, Услуги, Телефон, Часы работы,
	 * Ограничение веса. A field that is empty means its whole section is OMITTED, never rendered
	 * with a blank body — see {@see cardSection}'s own callers, each guarding its own `if`.
	 *
	 * Replaces the previous flat label-then-value rows this ran together as one unbroken block
	 * of small text — the operator's own words on the card before this task: "всё одним сплошным
	 * текстом, всё ужато".
	 *
	 * @param {Object} config
	 * @param {Object} point
	 * @returns {HTMLElement}
	 */
	function buildCardBody( config, point ) {
		var body = document.createElement( 'div' );
		body.className = 'woodev-pickup-card__body';

		var title = document.createElement( 'div' );
		title.className = 'woodev-pickup-card__title';
		title.innerHTML = fieldValue( point.name ); // eslint-disable-line -- server-escaped.
		body.appendChild( title );

		if ( fieldValue( point.postal_code ) ) {
			var postal = document.createElement( 'div' );
			postal.className = 'woodev-pickup-card__postal';
			postal.innerHTML = fieldValue( point.postal_code ); // eslint-disable-line -- server-escaped.
			body.appendChild( postal );
		}

		// Fixed order, spec V-12: Адрес → Способы оплаты → Услуги → Телефон → Часы работы →
		// Ограничение веса. A section whose value is empty is OMITTED entirely — never rendered
		// with a blank body — which is `cardSection()`'s callers each guarding their own `if`.
		if ( fieldValue( point.address ) ) {
			var addressContent = cardValue( 'woodev-pickup-card__address', fieldValue( point.address ) );

			if ( fieldValue( point.instruction ) ) {
				var howto = document.createElement( 'details' );
				howto.className = 'woodev-pickup-card__howto';

				var summary = document.createElement( 'summary' );
				summary.className = 'woodev-pickup-card__howto-summary';
				summary.textContent = text( config, 'howToGet' );

				var howtoContent = document.createElement( 'div' );
				howtoContent.innerHTML = fieldValue( point.instruction ); // eslint-disable-line -- server-escaped.

				howto.appendChild( summary );
				howto.appendChild( howtoContent );
				addressContent.appendChild( howto );
			}

			body.appendChild( cardSection( text( config, 'address' ), addressContent ) );
		}

		if ( Array.isArray( point.payment_methods ) && point.payment_methods.length > 0 ) {
			body.appendChild( cardSection( text( config, 'paymentMethods' ), buildChipList( point.payment_methods ) ) );
		}

		if ( Array.isArray( point.services ) && point.services.length > 0 ) {
			body.appendChild( cardSection( text( config, 'services' ), buildChipList( point.services ) ) );
		}

		if ( fieldValue( point.phone ) ) {
			body.appendChild( cardSection(
				text( config, 'phone' ),
				cardValue( 'woodev-pickup-card__phone', fieldValue( point.phone ) )
			) );
		}

		// Structured hours (issue #152): `schedule_rows` are grouped and escaped server-side
		// (`Pickup_Point::to_browser_array()`), so this only draws them — it never regroups days.
		// A point without them (a carrier with no structure, or the embedded provider's own
		// normalisation) falls back to the flat `work_time` string.
		var scheduleRows = buildScheduleRows( point.schedule_rows );

		// The schedule is the carrier's, in the POINT's time zone — never converted to the buyer's —
		// so the heading carries an info button saying so, for either form of the hours block.
		var hoursSection = null;

		if ( scheduleRows ) {
			hoursSection = cardSection( text( config, 'workTime' ), scheduleRows );
		} else if ( fieldValue( point.work_time ) ) {
			hoursSection = cardSection(
				text( config, 'workTime' ),
				cardValue( 'woodev-pickup-card__worktime', fieldValue( point.work_time ) )
			);
		}

		if ( hoursSection ) {
			addHoursTip( config, hoursSection );
			body.appendChild( hoursSection );
		}

		if ( null !== point.max_weight && undefined !== point.max_weight ) {
			var weightValue = document.createElement( 'div' );
			weightValue.className = 'woodev-pickup-card__weight';
			weightValue.textContent = formatWeightKg( point.max_weight ); // computed, plain text — not a point field.

			body.appendChild( cardSection( text( config, 'maxWeight' ), weightValue ) );
		}

		return body;
	}

	/**
	 * Builds the card's sticky footer: the "not selectable" warning (omitted
	 * entirely when the point IS selectable) and the CTA, whose label
	 * depends on whether this point is already the caller's selected one.
	 * `selectable.reason` is NOT a pre-escaped point field (see the file
	 * docblock) — it and the `blocked` i18n fallback are both written via
	 * `textContent`, never concatenated into markup.
	 *
	 * A disabled CTA is genuinely inert: the click listener itself checks
	 * `allowed` before emitting, so a disabled button can never emit
	 * `select` even if something external clicked it programmatically —
	 * `disabled` on the element and "the handler refuses" are two different
	 * guarantees, and both are needed (spec).
	 *
	 * NOT the only writer of `.woodev-pickup-card__warning` any more —
	 * {@see Panels.prototype.showSelectionError} writes into this same slot directly, for a
	 * transient transport failure, without going through a full render.
	 *
	 * ISSUE #223: `self._verdictPending` locks the CTA the same way `self._selectionBusy` does —
	 * see {@see Panels.prototype.setVerdictPending}'s own docblock for why the two are tracked
	 * (and released) independently rather than merged into one flag. `_selectionBusy` wins the
	 * LABEL when both happen to be true at once (see that method's docblock for the one real case
	 * where they overlap): a confirmation already on its way to the server is the more advanced,
	 * more customer-relevant state to report than "still checking availability", and CTA text
	 * choices elsewhere in this function already follow the same "most specific state wins"
	 * pattern (`confirming` over `continueCheckout`/`select`).
	 *
	 * @param {Panels} self
	 * @param {Object} point
	 * @returns {HTMLElement}
	 */
	function buildCardFooter( self, point ) {
		var footer = document.createElement( 'div' );
		footer.className = 'woodev-pickup-card__footer';

		var selectable = point.selectable || { allowed: true, reason: null };

		if ( ! selectable.allowed ) {
			var warning = document.createElement( 'div' );
			warning.className = 'woodev-pickup-card__warning';
			warning.textContent = selectable.reason || text( self._config, 'blocked' );
			footer.appendChild( warning );
		}

		var isSelected = null !== self._selectedId && String( point.id ) === self._selectedId;
		var locked = self._selectionBusy || self._verdictPending;

		// Manager mode (#710): the chosen point's CTA is a MARK, not a prompt — `selected`, disabled,
		// `is-selected` for the stylesheet's tick. The storefront's `continueCheckout` state is a
		// checkout prompt and never renders here; `select` is the same key both modes share, worded
		// for a manager by the wizard («Выбрать»). Busy/pending labels are untouched: a verdict
		// check runs in both modes and its wording is about the point, not the person — and while
		// one runs, the button is busy, not marked (`is-busy` and `is-selected` both draw a
		// `::before`; the tick waits for the check to settle).
		var chosenHere = self._managerMode && isSelected;

		var cta = document.createElement( 'button' );
		cta.type = 'button';
		cta.className = 'woodev-pickup-card__cta' + ( locked ? ' is-busy' : '' ) + ( chosenHere && ! locked ? ' is-selected' : '' );
		cta.textContent = self._selectionBusy
			? text( self._config, 'confirming' )
			: ( self._verdictPending
				? text( self._config, 'checkingAvailability' )
				: ( isSelected
					? text( self._config, self._managerMode ? 'selected' : 'continueCheckout' )
					: text( self._config, 'select' ) ) );
		cta.disabled = ! selectable.allowed || locked || chosenHere;
		cta.addEventListener( 'click', function() {
			/*
			 * Two guards, not one, exactly as the pre-existing `selectable.allowed` guard is
			 * doubled by the `disabled` attribute: `disabled` is presentation, the refusal
			 * here is behaviour, and a programmatic `.click()` respects only the second. Reads
			 * `self._selectionBusy`/`self._verdictPending` directly rather than the closed-over
			 * `locked` above, matching this handler's own pre-existing style of reading
			 * `self._selectionBusy` fresh rather than a captured local.
			 */
			if ( ! selectable.allowed || self._selectionBusy || self._verdictPending ) {
				return;
			}

			// Manager mode: the point is already the wizard's; re-emitting would only re-run the
			// caller's `onSelect` for a choice that did not change. Read fresh, like the guards above.
			if ( self._managerMode && null !== self._selectedId && String( point.id ) === self._selectedId ) {
				return;
			}

			self._emit( 'select', point );
		} );
		footer.appendChild( cta );

		return footer;
	}

	/**
	 * Captures which element inside `self._cardEl` currently holds focus, as a class-token +
	 * position pair rather than a node reference — the node itself is about to be discarded by
	 * `renderCard()`'s own `empty()`, so nothing that outlives the rebuild can point at it
	 * directly. The first token of `className` is this file's own BEM convention for a stable,
	 * state-independent identity (the CTA's OWN modifier, `is-busy`, is exactly the kind of
	 * second token this deliberately ignores — see {@see buildCardFooter}), so the signature
	 * still matches after a redraw that only flipped a modifier class.
	 *
	 * Stored on `self._cardFocusIntent` (#171) rather than returned and used once: the
	 * busy/pending toggle (`setSelectionBusy()`/`setVerdictPending()`) DISABLES the CTA for the
	 * very redraw that runs this function, and a disabled control can never actually receive
	 * focus — the browser refuses `.focus()` on one outright, jsdom included, see
	 * {@see restoreCardFocus} — so a plain capture-then-restore pass would lose the memory on
	 * that exact frame and never recover it once the CTA becomes focusable again. Persisting the
	 * intent across calls is what lets a LATER `renderCard()` put focus back once it can — the
	 * «Забрать здесь» → «Проверяем…» → back sequence (#169) the card names as the motivating case.
	 *
	 * Three outcomes, evaluated on every `renderCard()` call:
	 * - focus is currently somewhere inside the card → record a fresh signature for it,
	 *   replacing whatever was stored before (the customer is demonstrably still engaged here).
	 * - focus is on `document.body` → leave the stored intent untouched. Removing a focused node
	 *   and a `disabled` CTA refusing focus both park focus on `body` as a side effect of THIS
	 *   file's own redraw, never a customer action — treating that as "moved away" would silently
	 *   drop the very intent this exists to carry across the disabled frame.
	 * - focus is anywhere else (outside the card, not `body`) → the customer, or a click handler
	 *   that ran before this call, genuinely moved focus elsewhere; drop the stored intent so this
	 *   or a later redraw does not steal it back (the naive save/restore bug the card warns about).
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function captureCardFocusIntent( self ) {
		var active = ( 'undefined' !== typeof document ) ? document.activeElement : null;

		if ( active && active !== self._cardEl && self._cardEl.contains( active ) ) {
			var token = ( active.className || '' ).split( /\s+/ )[ 0 ];

			self._cardFocusIntent = token
				? { className: token, index: Array.prototype.indexOf.call( self._cardEl.getElementsByClassName( token ), active ) }
				: null;

			return;
		}

		if ( active && active !== document.body ) {
			self._cardFocusIntent = null;
		}
	}

	/**
	 * Applies a signature {@see captureCardFocusIntent} stored, against the FRESH markup
	 * `self._cardEl` now holds — never the detached node the signature was taken from, which the
	 * rebuild already discarded.
	 *
	 * Only fires when `document.activeElement` is STILL `body` at this point, i.e. nothing
	 * between the capture and here already focused something else. Skips a `disabled` match
	 * rather than forcing it — a disabled control cannot legitimately hold focus, and forcing it
	 * would silently re-drop focus to `body` anyway, which is the exact #171 bug — and does NOT
	 * clear `self._cardFocusIntent` on a skip: leaving it in place is what lets a LATER redraw,
	 * once the control re-enables, pick the restore back up (see {@see captureCardFocusIntent}).
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function restoreCardFocus( self ) {
		var signature = self._cardFocusIntent;

		if ( ! signature || 'undefined' === typeof document || document.activeElement !== document.body ) {
			return;
		}

		var target = self._cardEl.getElementsByClassName( signature.className )[ signature.index ];

		if ( target && ! target.disabled ) {
			target.focus();
		}
	}

	/**
	 * Fully rebuilds the card from `self`'s current `_activeGroup`/
	 * `_activeIndex`/`_selectedId` — a no-op when no group is open. Called on
	 * every `openCard()`, tab click, and `setSelectedId()` while a card is
	 * open, so the CTA/warning/tabs always reflect the CURRENTLY active
	 * point, never a stale one left over from a previous render. Also called from
	 * `handleFilterCheckboxChange()` (round 3, coordinator fix) so an OPEN card reacts to the
	 * customer's own filter change immediately, not only on the next `setVisible()`.
	 *
	 * Round 3: if the point at `_activeIndex` has since been filtered out (its type was
	 * unchecked while the card was showing it — see {@see pointPassesFilter}), this falls back to
	 * the first STILL-VISIBLE point in the same group, updating `_activeIndex` to match, rather
	 * than rendering a card for a point the customer just excluded. If the group has no visible
	 * point left at all — every one of its types deselected, which can happen to one particular
	 * GROUP even though the LAST SELECTED TYPE GLOBALLY can never be unchecked (see the file
	 * docblock's "THE TYPE FILTER" note: a different group can keep that last type alive) — the
	 * card closes instead of showing an excluded point or an empty box.
	 *
	 * #171: every full rebuild below used to drop the customer's focus and scroll position —
	 * `empty()` discards the CTA/tabs/close button along with everything else, so a keyboard or
	 * screen-reader user confirming a point (which redraws the card TWICE, busy then settled) was
	 * silently dropped to `document.body`, and a customer scrolled down to the hours/services was
	 * thrown back to the top. Centralised HERE, the one place every caller's redraw funnels
	 * through, rather than patched at the `setSelectionBusy()` call site #169 added — see
	 * {@see captureCardFocusIntent}/{@see restoreCardFocus} for the focus half; `scrollTop` is
	 * read below BEFORE `empty()` (the only moment it still reflects the customer's actual
	 * position) and written back only once the new header/body/footer are in the DOM (setting it
	 * against the just-emptied, zero-height card would clamp to 0 in a real browser).
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function renderCard( self ) {
		hideHoursTip();
		captureCardFocusIntent( self );

		var scrollTop = self._cardEl.scrollTop;

		empty( self._cardEl );

		var group = self._activeGroup;

		if ( ! group ) {
			self._cardFocusIntent = null;

			return;
		}

		var point = group.points[ self._activeIndex ] || group.points[ 0 ];

		if ( ! pointPassesFilter( self, point ) ) {
			var fallbackIndex = -1;

			for ( var i = 0; i < group.points.length; i++ ) {
				if ( pointPassesFilter( self, group.points[ i ] ) ) {
					fallbackIndex = i;
					break;
				}
			}

			if ( -1 === fallbackIndex ) {
				// Nothing left in this group passes the filter — close rather than show an
				// excluded point or an empty card (see this function's own docblock).
				self._activeGroup = null;
				self._cardFocusIntent = null;
				setCardShown( self, false );

				return;
			}

			self._activeIndex = fallbackIndex;
			point = group.points[ fallbackIndex ];
		}

		self._cardEl.appendChild( buildCardHeader( self, group, point ) );
		self._cardEl.appendChild( buildCardBody( self._config, point ) );
		self._cardEl.appendChild( buildCardFooter( self, point ) );

		self._cardEl.scrollTop = scrollTop;
		restoreCardFocus( self );
	}

	// -------------------------------------------------------------------------
	// Type filter menu (Task 16, moved into the search control by Task 13, D-10/V-8)
	// -------------------------------------------------------------------------

	/**
	 * Closes the filter menu (`.hidden = true`) if a filter has ever been built — a no-op
	 * otherwise. The one place that actually flips the menu shut, shared by the toggle's own
	 * click handler, {@see Panels.prototype.renderSearchResults}'s "opening either menu closes the
	 * other" half, and round 3's new auto-close listeners below ({@see ensureFilterEl}'s
	 * `focusout` and outside-`click` handlers) — one function, so every closing path agrees.
	 *
	 * @since 2.0.2
	 * @param {Panels} self
	 * @returns {void}
	 */
	function closeFilterMenu( self ) {
		if ( self._filterMenuEl ) {
			self._filterMenuEl.hidden = true;
		}
	}

	/**
	 * Builds the filter's toggle/badge/menu DOM exactly ONCE per `Panels` instance — a no-op on a
	 * second call (guarded on `self._filterWrapEl`). Deferred until `setTypes()` actually needs it
	 * (a second distinct type has been seen) rather than built eagerly in `render()`, because
	 * whether a Panels instance ever needs a filter at all depends on data this constructor does
	 * not have yet (see the file docblock's "THE CONTROL'S HOME" note).
	 *
	 * The toggle and the menu are two independent, permanent children of the returned wrap — the
	 * badge is a permanent child of the TOGGLE (never inserted/removed the way Task 16's original
	 * version did), toggled purely via `.hidden`, matching every other optional-visibility element
	 * in this file (`{@see Panels.prototype.buildSearchLayout}`'s own reset button, for instance).
	 *
	 * ROUND 3 (operator live-review, defect B — "фильтр... висит постоянно открытым"): the menu
	 * now closes itself on TWO independent signals, matching the reference's own `ListBox`
	 * (`collapseOnBlur: true`) and mirroring the exact care already applied to the search results
	 * box (see {@see Panels.prototype.buildSearchLayout}'s own `focusout` handler):
	 *
	 *   - `focusout` on `wrap`, closing when focus lands OUTSIDE it (`relatedTarget` set and not a
	 *     descendant of `wrap`) — a `null` `relatedTarget` (focus left the document entirely — an
	 *     alt-tab, a click on browser chrome) deliberately does NOT close it, same reasoning as the
	 *     search box: that is not "the customer moved on".
	 *   - a `click` on `document`, closing when the click landed outside `wrap` — the customer's
	 *     most likely dismissal gesture is clicking the MAP, and a plain map click does not
	 *     necessarily move DOM focus at all, so `focusout` alone would miss it. This listener is
	 *     the one thing in this file attached to `document` rather than an element THIS file
	 *     owns, so it is also the one thing {@see Panels.prototype.destroy} must explicitly
	 *     remove — an element-scoped listener dies with its element when the stage is detached,
	 *     but a `document` listener does not, and this file has already been bitten once by a
	 *     listener that outlived its instance (the search debounce timer, see `destroy()`'s own
	 *     docblock).
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function ensureFilterEl( self ) {
		if ( self._filterWrapEl ) {
			return;
		}

		var wrap = document.createElement( 'div' );
		wrap.className = 'woodev-pickup-filter';

		var toggle = document.createElement( 'button' );
		toggle.type = 'button';
		toggle.className = 'woodev-pickup-filter__toggle';
		// `allTypes`, not `filterTypes` — see the file docblock's "TWO i18n KEYS" note; the menu
		// itself is titled separately, below.
		toggle.setAttribute( 'aria-label', text( self._config, 'allTypes' ) );
		toggle.innerHTML = FILTER_ICON_SVG; // eslint-disable-line -- static, framework-authored markup, no user input.

		var badge = document.createElement( 'span' );
		badge.className = 'woodev-pickup-filter__badge';
		badge.hidden = true;
		toggle.appendChild( badge );

		var menu = document.createElement( 'div' );
		menu.className = 'woodev-pickup-filter__menu';
		menu.hidden = true;

		var title = document.createElement( 'div' );
		title.className = 'woodev-pickup-filter__title';
		title.textContent = text( self._config, 'filterTypes' );
		menu.appendChild( title );

		// "Opening either menu closes the other" (spec V-8, Russian Post's own `menu--open`
		// behaviour): opening the filter menu hides the search results dropdown built by
		// `buildSearchLayout()`, when one exists (it does not when search is disabled). The
		// opposite direction — a results dropdown opening closes THIS menu — lives in
		// `renderSearchResults()`, the one place results actually become visible.
		toggle.addEventListener( 'click', function() {
			var opening = menu.hidden;

			menu.hidden = ! opening;

			if ( opening && self._searchResults ) {
				self._searchResults.hidden = true;
			}
		} );

		// Round 3, defect B — see this function's own docblock for both signals below.
		wrap.addEventListener( 'focusout', function( event ) {
			var next = event.relatedTarget;

			if ( null === next || wrap.contains( next ) ) {
				return;
			}

			closeFilterMenu( self );
		} );

		self._filterOutsideClickHandler = function( event ) {
			if ( ! menu.hidden && ! wrap.contains( event.target ) ) {
				closeFilterMenu( self );
			}
		};

		document.addEventListener( 'click', self._filterOutsideClickHandler );

		wrap.appendChild( toggle );
		wrap.appendChild( menu );

		self._filterWrapEl = wrap;
		self._filterToggleEl = toggle;
		self._filterMenuEl = menu;
		self._badgeEl = badge;
	}

	/**
	 * Attaches the (already-built) filter wrap to its home, exactly once: a SIBLING of
	 * `.woodev-pickup-search` inside the search control's own layout when
	 * {@see Panels.prototype.buildSearchLayout} built one (`self._controlsEl`), or the list panel
	 * otherwise — see the file docblock's "THE CONTROL'S HOME" note for why there are two homes at
	 * all. A no-op once already attached, and a no-op (rather than a throw) when NEITHER host
	 * exists yet, which cannot happen via the real call order (`render()` always runs before any
	 * `setTypes()` call) but costs nothing to guard.
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function attachFilterEl( self ) {
		if ( self._filterWrapEl.parentNode ) {
			return;
		}

		var host = self._controlsEl || self._listEl;

		if ( host ) {
			host.appendChild( self._filterWrapEl );
		}
	}

	/**
	 * True when `code` is currently SELECTED and is the ONLY selected code in
	 * `self._filterOrder` — i.e. unchecking it next would break the "at least one checked" rule
	 * (see the file docblock's "THE TYPE FILTER" note). Drives {@see syncFilterRowLocks}, which
	 * disables exactly this one checkbox (issue #243) instead of letting the click happen and
	 * silently reverting it afterwards.
	 *
	 * @since 2.0.2
	 * @param {Panels} self
	 * @param {string} code
	 * @returns {boolean}
	 */
	function isFilterCodeLocked( self, code ) {
		if ( ! Boolean( self._filterSelected[ code ] ) ) {
			return false;
		}

		return ! self._filterOrder.some( function( otherCode ) {
			return otherCode !== code && Boolean( self._filterSelected[ otherCode ] );
		} );
	}

	/**
	 * Walks the EXISTING `.woodev-pickup-filter__row` elements (never rebuilds them — that is
	 * {@see renderFilterRows}'s job) and, per row, sets its checkbox's `disabled` from
	 * {@see isFilterCodeLocked} and mirrors that onto the row's own `data-locked` hook for T4's
	 * CSS to key off (issue #243, same technique as `data-checked`, D2) — a pure cursor/paint
	 * affordance, never an explanatory label. Deliberately writes NO `title`/`aria-label`/tooltip
	 * of any kind: a `title` hint was tried and removed again (operator decision, issue #243
	 * follow-up — see the file docblock's "THE TYPE FILTER" note for the why); `disabled` is the
	 * whole signal. Called after every {@see renderFilterRows} rebuild (covers `setTypes()`,
	 * including a newly-seen type unlocking a previously sole-selected one) and again at the end
	 * of an ACCEPTED {@see handleFilterCheckboxChange} change, so locking/unlocking is immediate
	 * without a full row rebuild.
	 *
	 * @since 2.0.2
	 * @param {Panels} self
	 * @returns {void}
	 */
	function syncFilterRowLocks( self ) {
		var rows = self._filterMenuEl.querySelectorAll( '.woodev-pickup-filter__row' );

		Array.prototype.forEach.call( rows, function( row ) {
			var checkbox = row.querySelector( '.woodev-pickup-filter__checkbox' );

			if ( ! checkbox ) {
				return;
			}

			var locked = isFilterCodeLocked( self, checkbox.dataset.code );

			checkbox.disabled = locked;
			row.dataset.locked = locked ? 'true' : 'false';
		} );
	}

	/**
	 * Rebuilds the filter's checkbox rows from `self._filterOrder` — every
	 * type ever seen, in first-seen order, never fewer even when the LATEST
	 * `setTypes()` call reported only some of them (see the file docblock's
	 * "THE TYPE FILTER" note). Only the `.woodev-pickup-filter__row` elements
	 * are torn down and rebuilt here — the title lives in the same menu but is
	 * a separate, longer-lived child, appended once by {@see ensureFilterEl}
	 * and left alone here.
	 *
	 * Each row carries `data-checked="true"|"false"` (D2) — a plain reflection of its own
	 * checkbox's state at render time, for T4's CSS to key off without reaching for the sibling
	 * `<input>`'s `:checked` pseudo-class (a `<label>` row wrapping the checkbox makes that
	 * selector awkward to write correctly). {@see handleFilterCheckboxChange} keeps it in sync on
	 * every ACCEPTED change — never touched on a refused uncheck, since the checkbox itself is
	 * reverted and the row's true state (`true`) never actually changed.
	 *
	 * `label` is the same already-escaped shape a point's `type.label` is
	 * elsewhere in this file (it originates from the very same field), so it
	 * is written via `innerHTML` here too, not `textContent`.
	 *
	 * {@see syncFilterRowLocks} runs LAST, once every row exists — it disables whichever single
	 * checkbox is currently the sole selected type (issue #243), no explanatory text attached; this
	 * is what makes a newly-seen type (freshly inserted CHECKED by `setTypes()`) unlock a
	 * previously sole-selected one, since that call always ends up here.
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function renderFilterRows( self ) {
		var rows = self._filterMenuEl.querySelectorAll( '.woodev-pickup-filter__row' );

		Array.prototype.forEach.call( rows, function( row ) {
			row.parentNode.removeChild( row );
		} );

		self._filterOrder.forEach( function( code ) {
			var row = document.createElement( 'label' );
			row.className = 'woodev-pickup-filter__row';

			var checked = Boolean( self._filterSelected[ code ] );

			row.dataset.checked = checked ? 'true' : 'false';

			var checkbox = document.createElement( 'input' );
			checkbox.type = 'checkbox';
			checkbox.className = 'woodev-pickup-filter__checkbox';
			checkbox.checked = checked;
			checkbox.dataset.code = code;
			checkbox.addEventListener( 'change', function() {
				handleFilterCheckboxChange( self, code, checkbox, row );
			} );

			var labelEl = document.createElement( 'span' );
			labelEl.className = 'woodev-pickup-filter__label';
			labelEl.innerHTML = fieldValue( self._filterLabels[ code ] ); // eslint-disable-line -- server-escaped.

			row.appendChild( checkbox );
			row.appendChild( labelEl );
			self._filterMenuEl.appendChild( row );
		} );

		syncFilterRowLocks( self );
	}

	/**
	 * Reflects the current selection onto the toggle's `.is-filtered` class and the badge's
	 * `hidden`/text (D2, round 2 rework — see the file docblock's "THE BADGE'S 3+ RULE" note).
	 *
	 * `.is-filtered` on `.woodev-pickup-filter__toggle` is the WHOLE "something is filtered off"
	 * signal for a 2-type carrier: present whenever the selection is PARTIAL (strictly fewer
	 * selected than known types), full stop. The numeric badge is a stricter, ADDITIONAL signal —
	 * it un-hides only once BOTH the selection is partial AND there are
	 * {@see FILTER_BADGE_MIN_TYPES} or more known types, and its text is the number of types
	 * CURRENTLY SELECTED, never the number excluded. Below that type count a badge can only ever
	 * read "1" (two types, one deselected — there is no other partial state to be in), which is
	 * arithmetically indistinguishable from useful information; `.is-filtered` alone carries the
	 * signal instead. Task 13 changed the badge from attach/detach to a plain `.hidden` flip — it
	 * is a permanent child of the toggle (see {@see ensureFilterEl}), never inserted into or
	 * removed from the menu; this rework does not change that.
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function updateFilterBadge( self ) {
		var selectedCount = self._filterOrder.filter( function( code ) {
			return Boolean( self._filterSelected[ code ] );
		} ).length;

		var partial = selectedCount < self._filterOrder.length;

		self._filterToggleEl.classList.toggle( 'is-filtered', partial );

		var showBadge = partial && self._filterOrder.length >= FILTER_BADGE_MIN_TYPES;

		self._badgeEl.hidden = ! showBadge;

		if ( showBadge ) {
			self._badgeEl.textContent = String( selectedCount );
		}
	}

	/**
	 * Handles one checkbox's native `change` event.
	 *
	 * Issue #243: the LAST currently selected type's checkbox is now `disabled` by
	 * {@see syncFilterRowLocks} — the refusal is visible BEFORE the click (the control simply does
	 * not respond; deliberately no explanatory text, see the file docblock's "THE TYPE FILTER"
	 * note), rather than the click happening and the box flicking back on afterwards. The block
	 * below that reverts a refused uncheck and returns without emitting
	 * `typeFilterChange` is kept as DEFENCE IN DEPTH, not the primary mechanism any more: with the
	 * checkbox disabled the browser no longer dispatches `change` for it at all (a user click and
	 * even an imperative `.click()` both no-op on a disabled control), so this guard only still
	 * matters against something that forces the DOM state directly and dispatches `change` itself
	 * (e.g. a stray script, or a future browser that ever changes how it treats disabled controls).
	 * The invariant it protects — never leave the selection empty, because that would read to the
	 * customer as "there are no pickup points at all" (see the file docblock) — has not changed.
	 * Every other change is accepted, updates `row`'s `data-checked` and the badge/`.is-filtered`
	 * state, re-syncs which row is now locked, and emits the full list of currently selected codes.
	 *
	 * Round 3 (coordinator fix — "the filter applies to the map but not to the sidebar list"):
	 * also re-renders the LIST BODY here, synchronously, and the CARD if one is open
	 * ({@see renderCard}'s own fallback logic) — never waits for the next `setVisible()` viewport
	 * update. The operator's repro was exactly "uncheck a type and look at the list" with no map
	 * movement in between; a fix that only took effect on the next viewport change would have
	 * looked identical to the bug. Guarded on `self.root` (unset before `render()` has ever run) —
	 * a filter built via `buildSearchLayout()` alone in a test harness that never calls `render()`
	 * has no list body to rebuild yet, matching every other `self.root`/`self._listBodyEl` guard in
	 * this file.
	 *
	 * @param {Panels}       self
	 * @param {string}       code
	 * @param {HTMLInputElement} checkbox
	 * @param {HTMLElement}  row      the checkbox's own `.woodev-pickup-filter__row` (D2).
	 * @returns {void}
	 */
	function handleFilterCheckboxChange( self, code, checkbox, row ) {
		if ( ! checkbox.checked ) {
			var stillSelected = self._filterOrder.some( function( otherCode ) {
				return otherCode !== code && Boolean( self._filterSelected[ otherCode ] );
			} );

			if ( ! stillSelected ) {
				checkbox.checked = true;

				return;
			}
		}

		self._filterSelected[ code ] = checkbox.checked;
		row.dataset.checked = checkbox.checked ? 'true' : 'false';
		updateFilterBadge( self );
		syncFilterRowLocks( self );

		if ( self.root ) {
			renderList( self );
		}

		if ( self._activeGroup ) {
			renderCard( self );
		}

		var selected = self._filterOrder.filter( function( otherCode ) {
			return Boolean( self._filterSelected[ otherCode ] );
		} );

		self._emit( 'typeFilterChange', selected );
	}

	// -------------------------------------------------------------------------
	// Panels constructor
	// -------------------------------------------------------------------------

	/**
	 * @param {HTMLElement} container element the panels' root is appended into.
	 * @param {Object}      config    the pickup config (`i18n`, `lang`, `distanceUnitSystem`,
	 *                                `accentColor`, …).
	 * @constructor
	 */
	function Panels( container, config ) {
		this._container = container;
		this._config = config || {};

		/**
		 * @type {boolean} MANAGER MODE (#710 D3, operator decision 28.09.2026) — the same panels
		 * inside the admin order wizard, where the person choosing is a manager, not the buyer.
		 * `config.mode === 'manager'` and nothing else; absent, the panels are the storefront's,
		 * byte for byte. What the flag changes, and only this:
		 *
		 * - the sidebar is PERMANENT: `is-open` from `render()` on, {@see setStageOpen} never
		 *   lets it close, {@see Panels.prototype.toggleList} is a no-op and the toggle button
		 *   (with it the mobile «Показать карту» bar) is never built — a manager never needs the
		 *   map alone, and a drawer that can vanish is one more thing to find on a screen the
		 *   manager sees a hundred times a day;
		 * - the card's way back is a labelled «← К списку» control in place of the storefront's
		 *   ✕ ({@see buildCardHeader}) — the ✕ reads as «dismiss», and there is nothing to dismiss
		 *   to here, only the list underneath;
		 * - the CTA says `select` for any point and `selected` (disabled, marked) for the chosen
		 *   one ({@see buildCardFooter}) — the storefront's `continueCheckout` state is a checkout
		 *   prompt, and there is no checkout to continue in an admin wizard.
		 *
		 * Everything else — clustering, viewport loading, search, the type filter, the lazy
		 * verdict check, the message card — is a manager's tool as much as a buyer's and is left
		 * alone. The i18n keys the mode reads (`select`, `selected`, `backToList`) come from the
		 * wizard, which words them for a manager; rule I1 still holds — a missing key renders blank.
		 */
		this._managerMode = 'manager' === this._config.mode;
		this._groups = [];
		this._anchor = null;
		this._anchorLabel = null;
		this._selectedId = null;

		/**
		 * @type {boolean} true while a selection confirmation is in flight — see
		 * {@see Panels.prototype.setSelectionBusy}.
		 */
		this._selectionBusy = false;

		/**
		 * @type {boolean} true while the viewport strategy's lazy detail fetch (issue #219) is
		 * in flight FOR THE POINT THE CARD CURRENTLY SHOWS — see
		 * {@see Panels.prototype.setVerdictPending}. A SEPARATE flag from `_selectionBusy` above
		 * — see that method's own docblock for why the two must never be merged into one.
		 *
		 * @since 2.0.2
		 */
		this._verdictPending = false;
		this._activeGroup = null;
		this._activeIndex = 0;

		/**
		 * @type {{className: string, index: number}|null} which focusable element inside
		 * `_cardEl` a customer's keyboard/screen-reader focus was on across the most recent
		 * `renderCard()` — see {@see captureCardFocusIntent}/{@see restoreCardFocus} (#171).
		 */
		this._cardFocusIntent = null;
		this._listeners = {};

		// Task 16: the type filter menu accumulates first-seen types across
		// every `setTypes()` call and never forgets one — see the file
		// docblock's "THE TYPE FILTER" note.
		this._filterOrder = [];
		this._filterLabels = {};
		this._filterSelected = {};
		this._filterShown = false;

		// Task 13 (spec V-8): the filter's own DOM — built lazily by `setTypes()` (see the file
		// docblock's "THE CONTROL'S HOME" note), never here. `_controlsEl` is set only when
		// `buildSearchLayout()` actually builds a control (null when search is disabled), which is
		// exactly the signal `setTypes()` uses to decide where the filter attaches.
		this._controlsEl = null;
		// #1109 — the list row that opened the card (`{ groupKey, pointId }`), so closing the card can
		// hand focus back to it. Null whenever the card was opened any other way.
		this._cardOpener = null;
		this._filterWrapEl = null;
		this._filterToggleEl = null;
		this._filterMenuEl = null;
		this._badgeEl = null;

		// Round 3 (defect B): the `document`-level outside-click listener {@see ensureFilterEl}
		// attaches — unlike every other listener in this file, it is not scoped to an element this
		// instance owns, so `destroy()` must remove it explicitly by this same reference.
		this._filterOutsideClickHandler = null;

		// Task 11 (spec V-6): set only once `buildSearchLayout()` actually runs — a Panels instance
		// the caller never asks for a search layout (e.g. `config.search === false`) never gets
		// these, which is exactly why `renderSearchResults()` guards on `_searchResults` being unset.
		this._searchTimer = null;
		this._searchInput = null;
		this._searchResults = null;

		// Round 4: the `document`-level outside-click listener {@see Panels.prototype.buildSearchLayout}
		// attaches for the results box, same pattern/same reason as `_filterOutsideClickHandler`
		// above — not scoped to an element this instance owns, so `destroy()` must remove it by
		// this same reference.
		this._searchOutsideClickHandler = null;

		// Task 16 (spec V-4 stage 2): whether the stage is currently blocked on the FIRST points
		// fetch after the map was drawn — see {@see Panels.prototype.setBusy}. False until `render()`
		// builds the overlay `setBusy()` toggles; a caller asking before `render()` gets the correct
		// "not busy" answer regardless.
		this._busy = false;
		this._overlayEl = null;

		// Issues #222/#224: whether ANY background load (a bbox refetch, a lazy detail fetch) is
		// currently in flight — see {@see Panels.prototype.setLoading}. Same "false until render(),
		// but always tracked" shape as `_busy` above; `_progressEl`/`_listLoadingEl` are the two
		// elements {@see Panels.prototype.render} builds for it.
		this._loading = false;
		this._progressEl = null;
		this._listLoadingEl = null;
		this._loadingStatusEl = null;

		// Task 17 (spec V-5): the message card {@see Panels.prototype.showMessage} shows/hides —
		// null until `render()` builds it, exactly like `_overlayEl` above.
		this._messageEl = null;
		this._messageCardEl = null;
		this._messageTextEl = null;
		this._messageRetryEl = null;

		// The two zoom buttons {@see Panels.prototype.setZoomLimits} disables at either end of
		// the map's zoom range — null until `render()` builds them, exactly like the two above.
		this._zoomInEl = null;
		this._zoomOutEl = null;

		this.root = null;
	}

	/**
	 * Registers a listener for `event` — ADDS it, never replaces a
	 * previously-registered one for the same event (see the file docblock's
	 * "EVENT SEMANTICS" note).
	 *
	 * @param {string}   event
	 * @param {Function} cb
	 * @returns {void}
	 */
	Panels.prototype.on = function( event, cb ) {
		if ( ! this._listeners[ event ] ) {
			this._listeners[ event ] = [];
		}

		this._listeners[ event ].push( cb );
	};

	/**
	 * Calls every listener registered for `event` with `payload`.
	 *
	 * @param {string} event
	 * @param {*}      payload
	 * @returns {void}
	 */
	Panels.prototype._emit = function( event, payload ) {
		( this._listeners[ event ] || [] ).forEach( function( cb ) {
			cb( payload );
		} );
	};

	/**
	 * Builds the panels' DOM subtree — a single `.woodev-pickup-stage` wrapping a map mount
	 * point (see {@see getMapElement}) and the list/card panels — and appends the STAGE, never
	 * the panels directly, to the container supplied at construction (spec V-3). The stage is
	 * the positioning context every panel is `position: absolute` against; it begins BELOW the
	 * modal header, so no panel can reach it the way the old `position: fixed` panels did once
	 * `.woodev-modal__content` grew a centring `transform` — see `pickup.css`'s own docblock.
	 * This project never calls it twice on the same instance, but a second call would not
	 * duplicate the subtree either way: a pre-existing `.woodev-pickup-stage` is removed first
	 * (Task 16 fix — see that removal's own comment below for why this can no longer be a blind
	 * "clear everything" on the whole container).
	 *
	 * @returns {void}
	 */
	Panels.prototype.render = function() {
		var stage = document.createElement( 'div' );
		stage.className = 'woodev-pickup-stage';

		// Manager mode (#710): the sidebar is showing from the first paint and `is-manager` is the
		// stylesheet's hook for everything that differs (no toggle, the back control, the marked
		// CTA). `is-open` is set HERE, before any listener exists, so no `listToggle` fires for it —
		// the caller reads {@see Panels.prototype.getSidebarWidth} once its map is up instead.
		if ( this._managerMode ) {
			stage.classList.add( 'is-manager', 'is-open' );
		}

		// The accent host is the STAGE, not the panels element — the map (and so ymaps' own
		// controls pane, which carries the search/filter bar), the sidebar toggle, the zoom
		// control, the overlay and the message strip are all siblings of `panels`, and a
		// custom property only reaches descendants. See {@see applyAccentColor} (issue #212).
		applyAccentColor( stage, this._config );

		// The map mount point — this task only builds the DOM/CSS plumbing for it; a later
		// task rewires the caller to hand `getMapElement()` to the map provider's `init()`
		// instead of the raw modal container. Painted first so every panel draws over it.
		var map = document.createElement( 'div' );
		map.className = 'woodev-pickup-map';

		var root = document.createElement( 'div' );
		root.className = 'woodev-pickup-panels';

		var list = document.createElement( 'div' );
		list.className = 'woodev-pickup-list';

		// Two names, because this ONE control does two opposite things: closed it opens the
		// drawer (`drawerTitle`), open it collapses the drawer back to the map (`showMap`).
		// {@see setStageOpen} swaps the `aria-label` between them on every transition; the
		// initial state is closed, so it starts on `drawerTitle`.
		//
		// `drawerTitle` is also this key's ONLY remaining home: Task 7 (spec V-11) deleted the
		// list header it used to feed, since neither reference has one and it stated something
		// the customer could already see.
		var toggle = document.createElement( 'button' );
		toggle.type = 'button';
		toggle.className = 'woodev-pickup-list__toggle';
		toggle.setAttribute( 'aria-label', text( this._config, 'drawerTitle' ) );

		// The VISIBLE label (#168). Rendered in exactly one state — the mobile open-list bar,
		// where the control spans the panel's full width and a bare chevron would read as
		// decoration; `pickup.css` hides it everywhere else, where the button is a 44×44 icon.
		// `aria-hidden` because the button's own `aria-label` above is already its accessible
		// name (and matches this text whenever it is on screen), same convention as the filter
		// toggle's decorative SVG. Blank, never a hardcoded Russian default, if the key is
		// absent — rule I1.
		var toggleLabel = document.createElement( 'span' );
		toggleLabel.className = 'woodev-pickup-list__toggle-label';
		toggleLabel.setAttribute( 'aria-hidden', 'true' );
		toggleLabel.textContent = text( this._config, 'showMap' );

		toggle.appendChild( toggleLabel );

		var body = document.createElement( 'div' );
		body.className = 'woodev-pickup-list__body';

		list.appendChild( body );

		// Issues #222/#224: built once here, always present, HIDDEN BY DEFAULT — same "build
		// once, never create/destroy" discipline as `.woodev-pickup-overlay`/`.woodev-pickup-message`
		// above. A CHILD of `.woodev-pickup-list` (not a stage sibling), so it inherits the list's
		// own `position: absolute` box and covers exactly the list panel, never the card that can sit
		// above it (spec: an open card must stay live and uncovered during a refetch — see
		// `pickup.css`'s own note on why this element's own visibility rule additionally requires
		// `:not( .is-card )`).
		//
		// PURELY VISUAL — `aria-hidden`, deliberately NOT a `role="status"` live region. It carries
		// only a decorative spinner, and it is `display: none` whenever idle; an element hidden that
		// way is out of the accessibility tree entirely, so a live region here would be created
		// empty, populated while invisible, and then merely UN-HIDDEN. That is not a reliable
		// announcement trigger in any screen reader: what a live region announces is a change to the
		// TEXT INSIDE IT, and no text here would ever change. The announcement is carried instead by
		// the always-present region {@see Panels.prototype.render} builds on the stage below, whose
		// text {@see Panels.prototype.setLoading} writes and clears. Found by the Codex re-critic
		// pass on this branch, after a first attempt did exactly the unreliable thing.
		var listLoading = document.createElement( 'div' );
		listLoading.className = 'woodev-pickup-list__loading';
		listLoading.setAttribute( 'aria-hidden', 'true' );

		var listSpinner = document.createElement( 'span' );
		listSpinner.className = 'woodev-pickup-spinner';
		listSpinner.setAttribute( 'aria-hidden', 'true' );
		listLoading.appendChild( listSpinner );

		list.appendChild( listLoading );

		var card = document.createElement( 'div' );
		card.className = 'woodev-pickup-card';

		root.appendChild( list );
		root.appendChild( card );

		stage.appendChild( map );
		stage.appendChild( root );

		// The toggle is a SIBLING of the panels, on the stage — never a child of the list it
		// controls. Two reasons, both learned by getting it wrong first:
		//
		// 1. Geometry. `right`/`bottom` on an absolutely-positioned element resolve against its
		//    nearest positioned ancestor. Inside the list, `right: calc( min( 320px, 100% - 48px )
		//    + 16px )` measured `100%` against the LIST's own 320px box, not the stage's — the
		//    open-state offset came out 288px instead of 336px and the button sat on top of the
		//    panel it was supposed to stand beside.
		// 2. Visibility. A control that opens a hidden panel must not live inside it. As a child
		//    it could only survive `visibility: hidden` (a descendant can restore its own
		//    visibility; nothing survives `display: none`), which forced the panels to be hidden
		//    the weaker way and left their full-height boxes swallowing clicks meant for the map.
		//
		// Never built in manager mode (#710): a permanent sidebar has nothing to toggle, and the
		// button's mobile «Показать карту» bar is the checkout's affordance, not a manager's.
		if ( ! this._managerMode ) {
			stage.appendChild( toggle );
		}

		// Task 14 (spec V-13): our own zoom control — two square 36×36 buttons, «+» over «−», at
		// `left: 12px; bottom: 70px`. A stage sibling for the SAME two reasons the toggle above
		// is (geometry resolves against the stage, not a panel; a control fixed to a screen
		// corner must not live inside something that can go `display: none`). ymaps' own
		// `ZoomControl` is deleted from map-provider-yandex.js's `_buildMap()` in its favour —
		// Russian Post's square-button look at Yandex.Delivery's bottom-left position, replacing
		// the default slider that used to sit adrift at `left: 70` in the middle of the map.
		var zoom = document.createElement( 'div' );
		zoom.className = 'woodev-pickup-zoom';

		var zoomIn = document.createElement( 'button' );
		zoomIn.type = 'button'; // Never omit: inside a checkout page a type-less button submits it.
		zoomIn.className = 'woodev-pickup-zoom__button woodev-pickup-zoom__button--in';
		zoomIn.setAttribute( 'aria-label', text( this._config, 'zoomInLabel' ) );
		zoomIn.textContent = '+';

		var zoomOut = document.createElement( 'button' );
		zoomOut.type = 'button';
		zoomOut.className = 'woodev-pickup-zoom__button woodev-pickup-zoom__button--out';
		zoomOut.setAttribute( 'aria-label', text( this._config, 'zoomOutLabel' ) );
		zoomOut.textContent = '−'; // U+2212 MINUS SIGN — a true minus, not a hyphen glyph.

		zoom.appendChild( zoomIn );
		zoom.appendChild( zoomOut );

		stage.appendChild( zoom );

		// Issues #222/#224: the top-edge progress bar — built once here, always present, HIDDEN by
		// default, same node-reuse discipline as the overlay/message below. Spans the MAP's full
		// width regardless of what the sidebar is doing (spec: under `viewport` the customer usually
		// pans with the panel collapsed, so a sidebar-only indicator would be invisible exactly when
		// it matters most). `y = 0`: the map already reserves a 64px top strip for the search bar
		// (`map.margin`, see `map-provider-yandex.js`'s own docblock) and the bar itself sits at
		// `top: 16px`, so this element's own few pixels at the very top lie clear above it — see
		// `pickup.css`'s own placement note.
		//
		// `aria-hidden="true"`: DECORATIVE, not `role="progressbar"`. An indeterminate progress bar
		// has no `aria-valuenow` to report (that is the whole meaning of "indeterminate" — there is
		// no known percentage), so `role="progressbar"` here would be an accessible control with
		// nothing correct to say about its own state. `.woodev-pickup-list__loading` above already
		// carries `role="status"` for the SAME loading state whenever the sidebar is the panel
		// showing; this element exists for the case that one does not cover (a collapsed sidebar
		// under `viewport`), where the customer has no assistive-tech-relevant control to lose either
		// way — the animation is a purely visual affordance here.
		var progress = document.createElement( 'div' );
		progress.className = 'woodev-pickup-progress';
		progress.setAttribute( 'aria-hidden', 'true' );

		var progressBar = document.createElement( 'span' );
		progressBar.className = 'woodev-pickup-progress__bar';
		progress.appendChild( progressBar );

		stage.appendChild( progress );

		// The ONE live region for the loading state (issues #222/#224). Permanently in the DOM and
		// permanently in the ACCESSIBILITY TREE — visually hidden by clipping, never by `display`/
		// `visibility`, both of which would take it back out of that tree and defeat the point.
		//
		// A live region announces a CHANGE TO ITS TEXT, not its own appearance, which is why this
		// is a stage sibling rather than something inside either indicator: both of those are
		// `display: none` while idle, and the sidebar one is additionally hidden whenever a card is
		// open or the sidebar is collapsed — i.e. exactly when the customer most needs telling that
		// the map is still working. This node is subject to none of that. {@see setLoading} writes
		// the text on the way in and clears it on the way out, so a repeated load announces again.
		var status = document.createElement( 'p' );
		status.className = 'woodev-pickup-visually-hidden';
		status.setAttribute( 'role', 'status' );

		stage.appendChild( status );

		// Task 16 (spec V-4 stage 2): built once here, always present, HIDDEN by default — never
		// created/destroyed by `setBusy()` itself, matching `WoodevModal#showLoading()`'s own
		// "idempotent, additive" node-reuse discipline (see that file's docblock). A stage sibling,
		// appended LAST so it paints over the map/panels/zoom regardless of DOM order (the actual
		// stacking is `pickup.css`'s `z-index: 6` — the highest this file uses).
		var overlay = document.createElement( 'div' );
		overlay.className = 'woodev-pickup-overlay';
		overlay.setAttribute( 'role', 'status' );
		overlay.hidden = true;

		var spinner = document.createElement( 'span' );
		spinner.className = 'woodev-pickup-spinner';
		spinner.setAttribute( 'aria-hidden', 'true' );
		overlay.appendChild( spinner );

		stage.appendChild( overlay );

		// Task 17 (spec V-5): built once here, always present, HIDDEN by default — same
		// node-reuse discipline as the busy overlay above. Deliberately a SEPARATE element from
		// it, not a second use of `_overlayEl`: the busy overlay covers the WHOLE stage and its
		// `is-busy` companion class hides the search/filter controls on purpose (nothing has
		// loaded yet, see that overlay's own docblock) — this message must do neither, since
		// the customer can still search or change the filter while it shows (s48 decision, see
		// {@see Panels.prototype.showMessage}). The wrapper itself is `pointer-events: none`
		// (`pickup.css`) so it never blocks clicks anywhere except the small centred card inside
		// it, which is what actually paints over the map (spec V-5's "centred card over the
		// map, never a replacement for the interface").
		var message = document.createElement( 'div' );
		message.className = 'woodev-pickup-message';
		message.setAttribute( 'role', 'status' );
		message.hidden = true;

		var messageCard = document.createElement( 'div' );
		messageCard.className = 'woodev-pickup-message__card';

		var messageText = document.createElement( 'p' );
		messageText.className = 'woodev-pickup-message__text';
		messageCard.appendChild( messageText );

		message.appendChild( messageCard );
		stage.appendChild( message );

		// Removes a STALE stage only — never the whole container (Task 16 fix; this used to be a
		// blind `empty( this._container )`). `pickup-mount.js` calls `modal.showLoading()` BEFORE
		// constructing this instance at all (spec V-4 stage 1), appending its spinner overlay
		// straight into this SAME container; wiping every child here deleted that overlay the
		// instant the panels rendered, so the modal's "map not ready yet" spinner was visible for
		// effectively zero time. This project still only ever calls `render()` once per instance
		// (see the docblock above) — this guard is for a hypothetical re-render, not the common case.
		var existingStage = this._container.querySelector( '.woodev-pickup-stage' );

		if ( existingStage ) {
			this._container.removeChild( existingStage );
		}

		this._container.appendChild( stage );

		this.root = root;
		this._stage = stage;
		this._mapEl = map;
		this._listEl = list;
		this._listBodyEl = body;
		this._cardEl = card;
		this._messageEl = message;
		this._messageCardEl = messageCard;
		this._messageTextEl = messageText;
		this._messageRetryEl = null;
		this._overlayEl = overlay;
		this._progressEl = progress;
		this._listLoadingEl = listLoading;
		this._loadingStatusEl = status;
		this._toggleEl = this._managerMode ? null : toggle;
		this._zoomInEl = zoomIn;
		this._zoomOutEl = zoomOut;

		var self = this;
		toggle.addEventListener( 'click', function() {
			self.toggleList();
		} );

		// The panels only emit the signed step (Task 14) — the map provider owns the actual
		// camera zoom (`WoodevYandexMapProvider#zoomBy`), keeping map-library behaviour out of
		// this file (D-3); the mount is what wires this event to that method.
		zoomIn.addEventListener( 'click', function() {
			self._emit( 'zoom', { step: 1 } );
		} );
		zoomOut.addEventListener( 'click', function() {
			self._emit( 'zoom', { step: -1 } );
		} );

		renderList( this );
	};

	/**
	 * Disables «+» and/or «−» when the camera has reached that end of the map's zoom range
	 * (operator's call, 08.08.2026: a button that stays clickable while doing nothing reads as
	 * a bug). `pickup.css` dims a disabled button, so the state is visible and not merely
	 * inert; `disabled` is the real attribute, not a class, so the button also stops taking
	 * focus and announces itself correctly to a screen reader.
	 *
	 * FAILS OPEN, deliberately. Both buttons are enabled at render and only ever change when
	 * something REPORTS a limit — a missing or non-boolean field leaves that button alone
	 * rather than guessing. A map provider that never emits `zoomChange` (the embedded one, or
	 * a third-party one written later against this same seam) therefore keeps two working
	 * buttons, which is the correct degradation: a live button at a limit is a harmless no-op,
	 * a dead button that should have worked is not. The RANGE itself is never known here —
	 * this file emits a signed step and nothing else about zoom (D-3); the provider owns both
	 * the range and the decision, exactly as it owns the camera.
	 *
	 * @since 2.0.2
	 * @param {Object}  limits
	 * @param {boolean} limits.canZoomIn  whether «+» still has somewhere to go.
	 * @param {boolean} limits.canZoomOut whether «−» still has somewhere to go.
	 * @returns {void}
	 */
	Panels.prototype.setZoomLimits = function( limits ) {
		var state = limits || {};

		if ( this._zoomInEl && 'boolean' === typeof state.canZoomIn ) {
			this._zoomInEl.disabled = ! state.canZoomIn;
		}

		if ( this._zoomOutEl && 'boolean' === typeof state.canZoomOut ) {
			this._zoomOutEl.disabled = ! state.canZoomOut;
		}
	};

	/**
	 * The element the map provider mounts its canvas into — a child of the stage (see
	 * {@see render}), painted first so every panel draws over it.
	 *
	 * @since 2.0.2
	 * @returns {HTMLElement}
	 */
	Panels.prototype.getMapElement = function() {
		return this._mapEl;
	};

	/**
	 * Toggles the busy state (Task 16, spec V-4 stage 2): a stage-wide spinner overlay and a
	 * non-interactive map, shown from the moment the map is drawn until the FIRST points fetch
	 * settles. Marks `.woodev-pickup-stage` with `is-busy` — `pickup.css`'s own rule off that class
	 * is what actually disables the map (`pointer-events: none`) and hides the search/filter
	 * controls (searching a pool that has not loaded yet is meaningless); this method only owns the
	 * class and the overlay's `hidden` flag, never the map's interactivity directly, so a map
	 * provider never has to know this state exists.
	 *
	 * A no-op on the class/overlay when called before `render()` — `isBusy()` still answers
	 * correctly either way, since `_busy` itself is always tracked.
	 *
	 * @since 2.0.2
	 *
	 * @param {boolean} busy
	 * @returns {void}
	 */
	Panels.prototype.setBusy = function( busy ) {
		this._busy = !! busy;

		if ( this._stage ) {
			this._stage.classList.toggle( 'is-busy', this._busy );
		}

		if ( this._overlayEl ) {
			this._overlayEl.hidden = ! this._busy;
		}
	};

	/**
	 * @since 2.0.2
	 * @returns {boolean}
	 */
	Panels.prototype.isBusy = function() {
		return this._busy;
	};

	/**
	 * Toggles the SHARED in-flight-background-load indicator (issues #222/#224): a top-edge
	 * progress bar spanning the whole map, shown for ANY background fetch regardless of what the
	 * sidebar is doing, plus a spinner overlay on the sidebar's own LIST body — but the list overlay
	 * only while the LIST is actually the panel showing, never while a card is open (an open card
	 * stays live and uncovered during a refetch: it is about one specific point, and a bbox refetch
	 * does not change its contents — covering it would hide the address/hours the customer is
	 * reading and block the select button for the duration).
	 *
	 * BOTH are pure CSS, keyed off `.woodev-pickup-stage`'s `is-loading` class here COMBINED with
	 * the EXISTING `is-open`/`is-card` classes {@see setStageOpen}/{@see Panels#openCard} already
	 * manage — this method only ever owns `is-loading`, never `is-open`/`is-card` themselves. That
	 * split is deliberate: the customer is free to open/close the sidebar or a card mid-load, and a
	 * CSS combinator re-evaluates which indicator shows for that on every such toggle for free —
	 * this method (and `pickup-mount.js`'s own caller) would otherwise have to re-run this same
	 * decision on every `listToggle`/`openCard()`/`closeCard()` too, just to keep it in sync.
	 *
	 * DELIBERATELY SEPARATE FROM `setBusy()` above (the FIRST-open, stage-wide overlay — measurement
	 * confirmed that one already works correctly and is left untouched) and `setSelectionBusy()`
	 * (the card's own confirmation lock, unrelated to a background LOAD): this state is the
	 * indicator for every background load AFTER the first one — a viewport pan/zoom refetch, a
	 * type-filter refetch, a lazy point-detail fetch (issue #219) — none of which either of the
	 * other two states cover. Showing this ALONGSIDE `setBusy()`'s own overlay during the very
	 * first fetch is acceptable and not specially suppressed here — see `pickup-mount.js`'s own
	 * `bumpLoading()`/`dropLoading()` docblock for why the caller does not special-case that fetch.
	 *
	 * Same "no-op on the class when called before `render()`, but the flag is still tracked" shape
	 * as {@see setBusy}'s own docblock — a caller asking {@see isLoading} before `render()` still
	 * gets the correct answer.
	 *
	 * @since 2.0.2
	 * @param {boolean} loading
	 * @returns {void}
	 */
	Panels.prototype.setLoading = function( loading ) {
		this._loading = !! loading;

		if ( this._stage ) {
			this._stage.classList.toggle( 'is-loading', this._loading );
		}

		// The non-visual half. Writing the text is what actually ANNOUNCES — a live region reports
		// a change to its contents, so un-hiding a pre-filled one says nothing (see the region's own
		// build note in {@see render}). Cleared on the way out so the NEXT load is a change again
		// rather than a rewrite of identical text, which some screen readers drop.
		//
		// Rule I1: the label comes from the plugin's own i18n bag and renders BLANK on a missing
		// key — never a hardcoded Russian default that would mask a PHP/JS key mismatch. A blank
		// announcement is the correct degradation here: silence, not a wrong language.
		if ( this._loadingStatusEl ) {
			this._loadingStatusEl.textContent = this._loading ? text( this._config, 'loading' ) : '';
		}
	};

	/**
	 * @since 2.0.2
	 * @returns {boolean}
	 */
	Panels.prototype.isLoading = function() {
		return this._loading;
	};

	/**
	 * Shows the plugin's own i18n text as a small centred card over the map (Task 17, spec V-5) —
	 * the framework's answer to "the pool is genuinely empty" or "the last request failed",
	 * looked up the SAME way every other label in this file is (see the file docblock's rule I1:
	 * a missing key renders BLANK, never a hardcoded Russian fallback that would mask a PHP/JS
	 * i18n-key mismatch). Deliberately NOT `setBusy()`'s stage-wide overlay: that one hides the
	 * search/filter controls and disables the map on purpose (nothing has loaded yet); this one
	 * must not, because the customer can still search or change the filter while an empty/error
	 * card is showing (s48 decision) — see {@see Panels.prototype.render}'s own note on why the
	 * card is a SEPARATE element from the busy overlay, never a second use of it.
	 *
	 * Every key grows a retry control EXCEPT those in {@see NO_RETRY_MESSAGE_KEYS}: an empty
	 * bulk/viewport result and a too-wide bbox have nothing to retry, only a different
	 * search/zoom to try — matching `WoodevModal#showError()` vs `#showEmpty()`'s identical
	 * split. Every OTHER key — the generic `'error'` and the mount's own specific
	 * `upstreamError`/`rateLimited`/`notFound` mappings alike — is a failed REQUEST, which is
	 * always worth retrying. Clicking retry emits `retryRequested` (no payload) rather than
	 * calling a caller-supplied function directly — this file never holds a reference to the
	 * mount's own `start()`, exactly like every other cross-file action here (`zoom`,
	 * `showNearestRequested`, …).
	 *
	 * Idempotent and replaceable: calling this again — with the same key or a different one —
	 * overwrites the previous text/retry state rather than stacking a second card. A no-op
	 * before `render()` (nothing to show it over yet).
	 *
	 * @since 2.0.2
	 *
	 * @param {string} key an i18n key, e.g. `'emptyLocality'`, `'emptyInView'`, `'error'`, `'zoomIn'`,
	 *                     or one of the mount's own specific error keys (`'upstreamError'`, …).
	 * @param {string=} ownText a ready sentence shown instead of the key's string (the server's own);
	 *                          the key still decides whether a retry is offered.
	 * @returns {void}
	 */
	Panels.prototype.showMessage = function( key, ownText ) {
		if ( ! this._messageEl ) {
			return;
		}

		this._messageTextEl.textContent = ownText || text( this._config, key );

		if ( this._messageRetryEl ) {
			this._messageCardEl.removeChild( this._messageRetryEl );
			this._messageRetryEl = null;
		}

		if ( -1 === NO_RETRY_MESSAGE_KEYS.indexOf( key ) ) {
			var self = this;
			var retryButton = document.createElement( 'button' );

			retryButton.type = 'button'; // Never omit: inside a checkout page a type-less button submits it.
			retryButton.className = 'woodev-pickup-message__retry';
			retryButton.textContent = text( this._config, 'retry' );
			retryButton.addEventListener( 'click', function() {
				self._emit( 'retryRequested', null );
			} );

			this._messageCardEl.appendChild( retryButton );
			this._messageRetryEl = retryButton;
		}

		this._messageEl.hidden = false;
	};

	/**
	 * Hides whatever {@see Panels.prototype.showMessage} last showed, if anything — called once a
	 * later fetch settles with a non-empty result, so the empty/error card never lingers over a
	 * map that has since drawn real points. The same node is reused on the next `showMessage()`
	 * call, matching `setBusy()`'s own "toggle `hidden`, never rebuild" discipline. A no-op
	 * before `render()`, and a harmless no-op when no message is currently showing.
	 *
	 * @since 2.0.2
	 * @returns {void}
	 */
	Panels.prototype.hideMessage = function() {
		if ( this._messageEl ) {
			this._messageEl.hidden = true;
		}
	};

	/**
	 * Sets (or clears) the distance anchor — the centre of the initial viewport by default, set
	 * ONCE when the picker opens and never updated as the customer pans/drags afterwards
	 * (`pickup-mount.js` calls this the first time the map provider's `visibleChange` fires — see
	 * `map-provider-yandex.js`'s `getCenter()` docblock for why that moment works under both map
	 * strategies), or a searched address when a search is active (Task 15); one rule, not two
	 * modes (see the file docblock). A live map-centre anchor was considered for issue #163 and
	 * rejected — `boundsChange` is `viewport`-strategy-only, so `bulk` would have had nothing to
	 * follow it with. Re-renders the list immediately so an already-open list re-sorts without
	 * waiting for the next `setVisible()`.
	 *
	 * `label` (Task 15) is the searched address text; it used to switch the list header to the
	 * `nearestTo` template and show a reset control, both DELETED in Task 7 (spec V-11) along
	 * with the plain header they shared an element with. `label` still has no OTHER effect today
	 * — Task 11 gave the search its own real affordance ({@see Panels.prototype.buildSearchLayout}),
	 * but that layout does not read `label` back into the input's displayed value; `label` is
	 * stored purely so this call shape survives, and so the anchor itself keeps driving the list's
	 * sort order. Existing single-argument callers (the map-centre case) are unaffected either way.
	 *
	 * `anchorCleared` fires whenever this call CLEARS the anchor (`latLng` is
	 * null/falsy) — see the file docblock's "EVENT SEMANTICS" note.
	 *
	 * @param {number[]|null} latLng `[lat, lng]`, or null to clear.
	 * @param {string}        [label] the searched address; stored for the anchor's sort order, no
	 *                                DOM effect (see above).
	 * @returns {void}
	 */
	Panels.prototype.setAnchor = function( latLng, label ) {
		this._anchor = latLng || null;
		this._anchorLabel = ( this._anchor && 'string' === typeof label && label.length > 0 ) ? label : null;

		if ( this.root ) {
			renderList( this );
		}

		if ( ! this._anchor ) {
			this._emit( 'anchorCleared', null );
		}
	};

	/**
	 * Sets the groups currently in the map's viewport and re-renders the list.
	 *
	 * Stores `groups` BY REFERENCE, not a copy — the group and point objects inside it stay
	 * shared with whoever handed them to us (the mount builds them once and also hands them to
	 * the map provider). `panels` holds no private copy, so {@see Panels.prototype.setPointVerdict}
	 * mutating a point in place is visible to every other holder of that same object, not just
	 * this instance.
	 *
	 * HEALS `_activeGroup`'S IDENTITY AGAINST THE FRESH SET (measured #225 root cause). The
	 * mount's `fetchAndSetPoints()` rebuilds groups via `geo.groupByPosition()` on EVERY refetch
	 * — a listing landing while a card is open hands this method brand-new group/point objects
	 * even when a group's `key` (its IDENTITY, not its object identity) is unchanged. Left
	 * unrepointed, `_activeGroup` keeps referencing the OLD, now-orphaned object while `_groups`
	 * holds the new one: {@see Panels.prototype.updatePoint}/{@see Panels.prototype.setPointVerdict}
	 * walk `_groups` (mutating the NEW object, `found` true) while {@see renderCard} reads
	 * `_activeGroup` (the OLD one) — a verdict that LOOKS applied is actually landing somewhere
	 * the card never looks again. Rig-measured: `afterRefusal_CTA: { disabled: false }` with the
	 * write landing in `_groups` while the card kept showing the pre-refusal, permissive verdict.
	 *
	 * @param {Array} groups
	 * @returns {void}
	 */
	Panels.prototype.setVisible = function( groups ) {
		this._groups = groups || [];

		if ( this._activeGroup ) {
			var freshActive = null;

			for ( var i = 0; i < this._groups.length; i++ ) {
				if ( this._groups[ i ].key === this._activeGroup.key ) {
					freshActive = this._groups[ i ];
					break;
				}
			}

			if ( freshActive ) {
				// Case A: the open card's group is still present in the new set (by `key`) —
				// repoint at the fresh object so every later read (this render, the next
				// `updatePoint()`/`setPointVerdict()`) sees LIVE data, not the orphaned one.
				// `_activeIndex` is re-resolved by point id rather than reused as a bare number:
				// it indexes into `points`, and nothing guarantees the fresh group's array keeps
				// the same order as the stale one it replaces.
				var currentPoint = this._activeGroup.points[ this._activeIndex ];
				var currentPointId = currentPoint ? String( currentPoint.id ) : null;
				var freshIndex = -1;

				if ( null !== currentPointId ) {
					for ( var j = 0; j < freshActive.points.length; j++ ) {
						if ( String( freshActive.points[ j ].id ) === currentPointId ) {
							freshIndex = j;
							break;
						}
					}
				}

				// BOTH identities must resolve, not just the group's. A group `key` is a
				// COORDINATE (co-located points share one), so a fresh group under the same key
				// can legitimately contain a DIFFERENT set of points — one filtered out by a type
				// change, one the carrier dropped, one whose tab index no longer exists. Falling
				// back to index 0 there, as this first did, silently swapped the card onto ANOTHER
				// PVZ under the customer while they were reading it: same card, same position on
				// screen, different address and different verdict. Found by the Codex critic pass.
				//
				// So an unresolvable point is treated exactly like the panned-out case below —
				// keep the stale object, keep showing the point the customer actually opened, and
				// let the direct-write path in `updatePoint()`/`setPointVerdict()` reach it.
				if ( -1 !== freshIndex ) {
					this._activeGroup = freshActive;
					this._activeIndex = freshIndex;
					renderCard( this );
				}
			}

			// Case B (`freshActive` stays null): the customer panned the point out of the new
			// viewport set. Deliberately KEEP the stale object rather than clearing
			// `_activeGroup` — an open card must not blank out or close just because its point
			// left the viewport. `updatePoint()`/`setPointVerdict()` cover this orphaned object
			// directly (see `activeGroupInGroups()`, below), since it is no longer reachable by
			// walking `_groups`.
		}

		renderList( this );
	};

	/**
	 * Builds the DOM and handlers for the `SearchControl`'s custom layout (Task 11, spec V-6).
	 *
	 * Returns a DETACHED element rather than mounting it: the map provider hands it to ymaps
	 * through `options.layout`, and ymaps decides where it actually lives (Task 12). Keeping
	 * construction here — rather than in the map-provider file — keeps D-3 intact (no map-library
	 * file renders point information) and lets this be tested without ymaps in the room.
	 *
	 * Two different events, deliberately — see the file docblock's "THE SEARCH VIEW" note:
	 *   - `searchType`   — debounced {@see SEARCH_DEBOUNCE_MS}ms, from {@see SEARCH_MIN_CHARS}
	 *                      characters, while typing. Filters the ALREADY LOADED pool. Free, local,
	 *                      no network.
	 *   - `searchSubmit` — on Enter or the magnifier only. Runs the geocoder, which spends the
	 *                      merchant's quota, so it never fires per keystroke — Russian Post's own
	 *                      model (verified in its bundle): it calls `control.search( value )` on
	 *                      submit and never uses `ymaps.suggest`.
	 *
	 * `renderSearchResults()` fills the `.woodev-pickup-search__results` element built here — see
	 * that method's own docblock for what happens when it is called before this one; this method's
	 * own {@see Panels.prototype.hideSearchResults} is the one that closes it again (round 2, D1e).
	 *
	 * `search` (the wrap containing the form and results) grows a `focusout` listener: when focus
	 * leaves it ENTIRELY — `event.relatedTarget` is set and NOT a descendant of `search` — the
	 * results box closes. A `relatedTarget` of `null` (focus left the document altogether — an
	 * alt-tab, a click on browser chrome) deliberately does NOT close it: treating that as "left"
	 * would blank the results out from under a customer who only switched tabs mid-search.
	 *
	 * ROUND 4 (operator live-review): `focusout` alone does not cover the customer's actual
	 * dismissal gesture — clicking the MAP — because a plain map click does not move DOM focus at
	 * all, so `focusout` never fires and the box stayed open ("результат поиска (список) висит
	 * открытым пока не выбрать из списка"). Reuses the EXACT pattern {@see ensureFilterEl} already
	 * established for the filter menu rather than inventing a second one: a `document`-level
	 * `click` listener, stored on `self._searchOutsideClickHandler` and removed in
	 * {@see Panels.prototype.destroy}, closing the box when the click landed outside `search`. A
	 * click INSIDE `search` (the input, the buttons, a result row) is excluded by the same
	 * `contains()` check, so it never fights with a result row's own pick handler or the reset
	 * button's own click handler. This listener only ever calls
	 * {@see Panels.prototype.hideSearchResults} — never touches the filter menu — so it cannot
	 * open/close that as a side effect either; the filter's own outside-click listener runs
	 * independently against its own wrap.
	 *
	 * There is no submit button — see the file docblock's "NO SUBMIT BUTTON" note. The form's own
	 * `submit` event (Enter, or a phone keyboard's "Перейти") is the whole of that path.
	 *
	 * @since 2.0.2
	 * @returns {HTMLElement|null} null when the plugin disabled search (`config.search === false`).
	 */
	Panels.prototype.buildSearchLayout = function() {
		var self = this;

		if ( false === this._config.search ) {
			return null;
		}

		var wrap = document.createElement( 'div' );
		wrap.className = 'woodev-pickup-controls';

		var search = document.createElement( 'div' );
		search.className = 'woodev-pickup-search';

		var form = document.createElement( 'form' );
		form.className = 'woodev-pickup-search__form';
		form.setAttribute( 'role', 'search' );

		var input = document.createElement( 'input' );
		input.type = 'search';
		input.className = 'woodev-pickup-search__input';
		input.setAttribute( 'placeholder', text( this._config, 'yourAddress' ) );
		input.setAttribute( 'aria-label', text( this._config, 'yourAddress' ) );

		var reset = document.createElement( 'button' );
		reset.type = 'button';
		reset.className = 'woodev-pickup-search__reset';
		reset.hidden = true;
		reset.setAttribute( 'aria-label', text( this._config, 'resetSearch' ) );
		reset.innerHTML = CLEAR_ICON_SVG; // eslint-disable-line -- static, framework-authored markup, no user input.

		var results = document.createElement( 'div' );
		results.className = 'woodev-pickup-search__results';
		results.hidden = true;

		form.appendChild( input );
		form.appendChild( reset );
		search.appendChild( form );
		search.appendChild( results );
		wrap.appendChild( search );

		form.addEventListener( 'submit', function( event ) {
			// Without this the browser submits the CHECKOUT form the modal was opened from —
			// see the task report/docblock note on why this line cannot be skipped.
			event.preventDefault();

			var value = input.value.trim();

			// Submitting supersedes whatever the customer was mid-typing: without this, pressing
			// Enter inside the debounce window runs BOTH paths for one query, and the local
			// keystroke result lands after the geocoder's and overwrites the richer answer with
			// the poorer one.
			window.clearTimeout( self._searchTimer );

			if ( value.length ) {
				self._emit( 'searchSubmit', { query: value } );
			}
		} );

		input.addEventListener( 'input', function() {
			var value = input.value.trim();

			reset.hidden = 0 === value.length;

			window.clearTimeout( self._searchTimer );

			if ( value.length < SEARCH_MIN_CHARS ) {
				return;
			}

			self._searchTimer = window.setTimeout( function() {
				self._emit( 'searchType', { query: value } );
			}, SEARCH_DEBOUNCE_MS );
		} );

		reset.addEventListener( 'click', function() {
			window.clearTimeout( self._searchTimer );
			input.value = '';
			reset.hidden = true;
			self.hideSearchResults();
			self._emit( 'searchReset', {} );
		} );

		// Round 2, D1e: closes the results box the moment focus leaves the search wrap entirely —
		// see this method's own docblock for the `relatedTarget` null-vs-outside distinction.
		search.addEventListener( 'focusout', function( event ) {
			var next = event.relatedTarget;

			if ( null === next || search.contains( next ) ) {
				return;
			}

			self.hideSearchResults();
		} );

		// Round 4: the map-click case `focusout` cannot cover — see this method's own docblock.
		// Same pattern as {@see ensureFilterEl}'s outside-click listener, own reference stored so
		// {@see Panels.prototype.destroy} can remove it.
		self._searchOutsideClickHandler = function( event ) {
			if ( ! results.hidden && ! search.contains( event.target ) ) {
				self.hideSearchResults();
			}
		};

		document.addEventListener( 'click', self._searchOutsideClickHandler );

		this._searchInput = input;
		this._searchResults = results;
		this._controlsEl = wrap;
		return wrap;
	};

	/**
	 * Builds the search results' TWO independent sections (Task 15, D-6) into
	 * `self._searchResults` — matching pool points and geocoder address suggestions, each OMITTED
	 * ENTIRELY (not an empty heading) when its own array is empty (see {@see buildSearchSection}).
	 * Fully rebuilds the container on every call, matching every other render function in this
	 * file. The SHARED painting logic behind both {@see Panels.prototype.renderSearchResults} (a
	 * COMPLETED search) and {@see Panels.prototype.previewSearchResults} (round 3, defect A — the
	 * live, still-typing preview) — those two methods differ ONLY in what an empty result means,
	 * which is exactly the distinction defect A was about; the painting itself is identical either
	 * way, so it lives here once rather than twice.
	 *
	 * @param {Panels} self
	 * @param {Object} results
	 * @param {Array}  [results.points]    matching points from the loaded pool.
	 * @param {Array}  [results.addresses] geocoder address suggestions, `{ displayName }` each.
	 * @returns {boolean} true when at least one section was actually painted.
	 */
	function paintSearchSections( self, results ) {
		var points = ( results && results.points ) || [];
		var addresses = ( results && results.addresses ) || [];

		empty( self._searchResults );

		var pointsSection = buildSearchSection(
			'points',
			text( self._config, 'sectionPoints' ),
			points,
			function( point ) {
				return buildSearchPointItem( self, point );
			}
		);

		if ( pointsSection ) {
			self._searchResults.appendChild( pointsSection );
		}

		var addressesSection = buildSearchSection(
			'addresses',
			text( self._config, 'sectionAddresses' ),
			addresses,
			function( address, index ) {
				return buildSearchAddressItem( self, address, index );
			}
		);

		if ( addressesSection ) {
			self._searchResults.appendChild( addressesSection );
		}

		return Boolean( pointsSection || addressesSection );
	}

	/**
	 * Renders the results of a COMPLETED search — the deliberate submit that actually spent the
	 * merchant's geocoding quota — into the results container
	 * {@see Panels.prototype.buildSearchLayout} builds. When BOTH sections come back empty, renders
	 * `text( config, 'noResults' )` instead of an empty box (Task 11, spec V-6): for a search that
	 * genuinely ran and genuinely found nothing, that verdict is correct and stays correct until
	 * the next submit, reset, or pick.
	 *
	 * Round 3, defect A: this is now explicitly the COMPLETED-search half of a two-method pair —
	 * see {@see Panels.prototype.previewSearchResults} for the other half, the live/instant preview
	 * while the customer is still typing, which must NEVER show this same `noResults` verdict for
	 * a search that has not actually run. Before this split, one method served both callers and
	 * the wrong one showed a verdict for a preview that had not finished — the operator's own
	 * words: "«Поиск не дал результатов.» ... висит так до тех пор пока не нажмёшь иконку «лупа»
	 * или «крестик»". Naming the two calls differently is deliberate — the distinction is made
	 * explicit at the CALL BOUNDARY, not guessed at from the shape of `results` inside a single
	 * renderer, so a future caller cannot mix the two up by accident.
	 *
	 * A no-op when `buildSearchLayout()` has never been called (`_searchResults` unset) — the
	 * layout is built on demand and this method must not throw just because it ran first.
	 *
	 * Task 13 (spec V-8): un-hiding the results box is also the OTHER half of "opening either menu
	 * closes the other" — see `buildSearchLayout()`'s filter toggle handler for the reverse
	 * direction. A filter menu left open while a search result appears would sit on top of it or
	 * beside it fighting for the same corner of screen, so this is one of the two places (with
	 * {@see Panels.prototype.previewSearchResults}) that actually shows results and therefore needs
	 * to close it.
	 *
	 * @param {Object} results
	 * @param {Array}  [results.points]    matching points from the loaded pool.
	 * @param {Array}  [results.addresses] geocoder address suggestions, `{ displayName }` each.
	 * @returns {void}
	 */
	Panels.prototype.renderSearchResults = function( results ) {
		if ( ! this._searchResults ) {
			return;
		}

		closeFilterMenu( this );

		var painted = paintSearchSections( this, results );

		this._searchResults.hidden = false;

		if ( ! painted ) {
			var noResults = document.createElement( 'div' );
			noResults.className = 'woodev-pickup-search__empty';
			noResults.textContent = text( this._config, 'noResults' );
			this._searchResults.appendChild( noResults );
		}
	};

	/**
	 * Renders the search view's live, INSTANT preview while the customer is still typing (round 3,
	 * defect A). The debounced local match against the ALREADY-LOADED pool has not spent the
	 * merchant's geocoding quota and the customer has not finished typing, so matching nothing YET
	 * is the normal case, not a failure — unlike {@see Panels.prototype.renderSearchResults} (the
	 * COMPLETED-search half of this pair), an empty preview must show NOTHING at all, never the
	 * `noResults` verdict. Shares {@see paintSearchSections} with that method; the two differ ONLY
	 * in what an empty result means for their respective caller.
	 *
	 * An empty preview calls {@see Panels.prototype.hideSearchResults} — closes the box outright,
	 * exactly like a reset or a pick — rather than painting anything, so nothing lingers on screen
	 * asserting a verdict about a search that was never actually run.
	 *
	 * A no-op when `buildSearchLayout()` has never been called, matching every other guarded method
	 * in this section.
	 *
	 * @since 2.0.2
	 * @param {Object} results
	 * @param {Array}  [results.points]    matching points from the ALREADY-LOADED pool.
	 * @param {Array}  [results.addresses] unused for a preview — the geocoder is never queried by
	 *                                     `searchType`, only by `searchSubmit` — accepted anyway so
	 *                                     the two methods share one call shape.
	 * @returns {void}
	 */
	Panels.prototype.previewSearchResults = function( results ) {
		if ( ! this._searchResults ) {
			return;
		}

		var painted = paintSearchSections( this, results );

		if ( ! painted ) {
			this.hideSearchResults();

			return;
		}

		closeFilterMenu( this );
		this._searchResults.hidden = false;
	};

	/**
	 * Empties and hides the search-results container WITHOUT ever rendering anything into it —
	 * round 2's direct answer to D1e/D1a ("the clear round-trip re-opens the box it just closed"):
	 * before this method existed, the ONLY way to close the results box was
	 * {@see Panels.prototype.renderSearchResults} itself, and calling that with a genuinely empty
	 * result immediately reopens it to show `noResults` — there was no way to say "close this and
	 * show nothing" as a distinct instruction from "a search came back empty".
	 *
	 * Called from every place a search interaction ends without the customer wanting to see the
	 * list any more: a point pick, an address pick (both in the "Search view" section above), the
	 * reset button's own click handler, and a `focusout` of the search wrap once focus leaves it
	 * entirely (all three wired in {@see Panels.prototype.buildSearchLayout}). The mount wires this
	 * to the map provider's `searchCleared` event too (T3's side of the contract; this file does
	 * not listen for that event itself).
	 *
	 * A no-op before `buildSearchLayout()` has ever run (`_searchResults` unset), matching every
	 * other guarded method in this section — closing a box that was never built is not an error.
	 *
	 * @since 2.0.2
	 * @returns {void}
	 */
	Panels.prototype.hideSearchResults = function() {
		if ( ! this._searchResults ) {
			return;
		}

		empty( this._searchResults );
		this._searchResults.hidden = true;
	};

	/**
	 * Renders the explicit "nothing nearby" empty state (Task 15, D-6): the
	 * `nothingNearby` message, the nearest point's name and distance, and a
	 * button offering to show it anyway — never a silently empty map, which
	 * would read to the customer as "there are no pickup points at all".
	 * Replaces the list body's current content; `info.name` is an
	 * already-`esc_html()`-escaped point field (written via `innerHTML`,
	 * matching every other point field in this file), `info.distanceMeters`
	 * is formatted through `pickup-geo.js`'s own `formatDistance()` so it
	 * never disagrees with the distance shown anywhere else on screen.
	 *
	 * @param {Object} info
	 * @param {number} info.distanceMeters distance to the nearest point, in metres.
	 * @param {string} info.name           the nearest point's (already-escaped) name.
	 * @returns {void}
	 */
	Panels.prototype.showNothingNearby = function( info ) {
		var self = this;

		empty( this._listBodyEl );

		var wrap = document.createElement( 'div' );
		wrap.className = 'woodev-pickup-list__nothing-nearby';

		var message = document.createElement( 'p' );
		message.className = 'woodev-pickup-list__nothing-nearby-message';
		message.textContent = text( this._config, 'nothingNearby' );
		wrap.appendChild( message );

		var detail = document.createElement( 'p' );
		detail.className = 'woodev-pickup-list__nothing-nearby-detail';

		var nameEl = document.createElement( 'span' );
		nameEl.innerHTML = fieldValue( info && info.name ); // eslint-disable-line -- server-escaped point field.
		detail.appendChild( nameEl );

		var distanceEl = document.createElement( 'span' );
		distanceEl.textContent = ' (' + geo.formatDistance( info && info.distanceMeters, this._config ) + ')';
		detail.appendChild( distanceEl );

		wrap.appendChild( detail );

		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'woodev-pickup-list__show-nearest';
		button.textContent = text( this._config, 'showNearest' );
		button.addEventListener( 'click', function() {
			self._emit( 'showNearestRequested', info );
		} );
		wrap.appendChild( button );

		this._listBodyEl.appendChild( wrap );
	};

	/**
	 * Reports the point types currently known to the caller (Task 16, D-10; relocated by Task 13,
	 * spec V-8). Accumulates every distinct `{ code, label }` pair FIRST-SEEN across every call —
	 * a type once seen is never forgotten, even when a later call reports fewer — and builds/shows
	 * the filter once a SECOND distinct type has ever been seen. Once shown, the filter is never
	 * detached again (see the file docblock's "THE TYPE FILTER" note). A newly-seen type defaults
	 * to selected; a type already known keeps its current selection state across repeated calls.
	 *
	 * The DOM itself is built and attached HERE, lazily, on whichever call first reaches 2+ types —
	 * never in `render()` — because where it attaches (see {@see attachFilterEl}) depends on
	 * whether `buildSearchLayout()` ever ran, which this method has no control over and must not
	 * assume either way.
	 *
	 * MANAGER MODE (#710 rig round 2, finding 4b, coordinator's decision): the toggle/menu never
	 * builds there — the tariff the order is placed under already fixes the point type, so a
	 * second control for the same thing is redundant chrome the admin wizard does not need. The
	 * bookkeeping above (`_filterLabels`/`_filterOrder`/`_filterSelected`) still runs unconditionally
	 * so {@see pointPassesFilter} keeps working off it — every code it records defaults to
	 * selected, and manager mode has no UI to ever flip one off, so nothing is actually filtered
	 * out; only the ADDRESS SEARCH stays, per the same finding.
	 *
	 * @param {Array} types `{ code, label }` pairs.
	 * @returns {void}
	 */
	Panels.prototype.setTypes = function( types ) {
		var self = this;

		( types || [] ).forEach( function( type ) {
			if ( ! type || 'string' !== typeof type.code ) {
				return;
			}

			if ( ! Object.prototype.hasOwnProperty.call( self._filterLabels, type.code ) ) {
				self._filterOrder.push( type.code );
				self._filterSelected[ type.code ] = true;
			}

			self._filterLabels[ type.code ] = type.label;
		} );

		if ( self._managerMode ) {
			return;
		}

		if ( ! self._filterShown && self._filterOrder.length >= 2 ) {
			self._filterShown = true;
		}

		if ( ! self._filterShown ) {
			return;
		}

		ensureFilterEl( self );
		attachFilterEl( self );

		renderFilterRows( self );
		updateFilterBadge( self );
	};

	/**
	 * Gives up on the search layout as the filter's home and makes the list panel its home (#1445).
	 * The layout `buildSearchLayout()` returns is mounted by the MAP provider alone, once its
	 * library has loaded; when the map fails (#1370/#1427) it is never put in the document, so a
	 * filter parked in it — already built, or built by a later `setTypes()` — would stay invisible.
	 * The session calls this on a map-script failure. Safe to call at any time and any number of
	 * times: with no filter built yet it only redirects the later attach.
	 *
	 * @since 2.0.14
	 * @returns {void}
	 */
	Panels.prototype.moveFilterToList = function() {
		this._controlsEl = null;

		if ( this._filterWrapEl && this._listEl ) {
			this._listEl.appendChild( this._filterWrapEl );
		}
	};

	/**
	 * Shows or hides the card over the list: flips the stage's `is-card` class AND marks the list
	 * `inert` for exactly as long as the card covers it (#1109). The card sits ABOVE the list at a
	 * higher `z-index` rather than replacing it, so without `inert` every row stays a tab stop
	 * behind the card: a keyboard customer tabs through invisible rows (and Space on one re-opens
	 * the card on a different point) before reaching the card's own controls. `inert` also takes
	 * the covered rows out of the accessibility tree and out of pointer hit-testing, which is what
	 * the card already does visually. ONE place owns the class, so no route that dismisses the card
	 * (`closeCard()`, `openList()`, a sidebar collapse, a filter that empties the group) can leave
	 * the list stuck inert or the card shown over a live list.
	 *
	 * @param {Panels}  self
	 * @param {boolean} shown
	 * @returns {void}
	 */
	function setCardShown( self, shown ) {
		self._stage.classList.toggle( 'is-card', shown );

		if ( shown ) {
			self._listEl.setAttribute( 'inert', '' );
		} else {
			self._listEl.removeAttribute( 'inert' );
		}
	}

	/**
	 * Whether keyboard focus is inside the card, or nowhere (`document.body`) — the two states a
	 * just-dismissed card leaves behind it. Focus on anything else (the map toggle, a control
	 * outside the sidebar) is the customer's own choice and is never stolen.
	 *
	 * @param {Panels} self
	 * @returns {boolean}
	 */
	function cardHoldsFocus( self ) {
		var active = document.activeElement;

		return !! self._cardEl && ( null === active || document.body === active || self._cardEl.contains( active ) );
	}

	/**
	 * Moves focus to the card's first control — the close button, or «← К списку» in manager
	 * mode. The same convention the modal shell uses on open (`woodev-modal.js` focuses its own
	 * close button), and the card's first tab stop, so a Tab from here walks the card in reading
	 * order. Without it the focus stays on the row, which the card now covers (#1109).
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function focusCardEntry( self ) {
		var entry = self._cardEl.querySelector( '.woodev-pickup-card__back, .woodev-pickup-card__close' );

		if ( entry ) {
			entry.focus();
		}
	}

	/**
	 * Returns focus to the list row that opened the card, looked up fresh in the CURRENT list
	 * body — the list is rebuilt on every selection change, so a node reference taken at open
	 * time would be detached by now. A co-located group's opener is its per-point button, a
	 * single-point group's is the row itself. A row that no longer exists (filtered out meanwhile)
	 * leaves focus alone.
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function restoreListFocus( self ) {
		var opener = self._cardOpener;

		if ( ! opener || ! self._listBodyEl ) {
			return;
		}

		var items = self._listBodyEl.getElementsByClassName( 'woodev-pickup-list__item' );

		for ( var i = 0; i < items.length; i++ ) {
			if ( items[ i ].dataset.groupKey !== String( opener.groupKey ) ) {
				continue;
			}

			var points = items[ i ].getElementsByClassName( 'woodev-pickup-list__point' );
			var target = items[ i ];

			for ( var j = 0; j < points.length; j++ ) {
				if ( points[ j ].dataset.pointId === String( opener.pointId ) ) {
					target = points[ j ];
					break;
				}
			}

			target.focus();

			return;
		}
	}

	/**
	 * Returns focus to the persistent search input after a search-opened card closes.
	 *
	 * @param {Panels} self
	 * @returns {void}
	 */
	function restoreSearchFocus( self ) {
		if ( self._searchInput ) {
			self._searchInput.focus();
		}
	}

	/**
	 * Sets `.woodev-pickup-stage`'s `is-open` class to exactly `open`, and emits `listToggle`
	 * (`{ open, width }`) — but ONLY when this call actually CHANGES the visible open state (round
	 * 2, coordinator fix — the second half of operator defect 5, plus defect 8). `listToggle` is
	 * the ONLY event the mount listens to in order to call `provider.setMargin( open, width )`
	 * (ymaps' `map.margin.addArea()`), which is what reserves the sidebar's screen area so the map
	 * knows not to centre a point underneath it. Before this helper existed, {@see
	 * Panels.prototype.openList} and {@see Panels.prototype.openCard} flipped `is-open` on WITHOUT
	 * telling anyone: a marker click slid the sidebar in, ymaps was never told, and
	 * `focusGroup()`'s camera move (`useMapMargin: true`) had nothing reserved to avoid — the point
	 * landed off-centre, under the panel that had just opened. The same missing reservation also
	 * let the sidebar sit over ymaps' own copyright strip (defect 8), which its ToS forbids.
	 *
	 * {@see Panels.prototype.toggleList}, {@see Panels.prototype.openList}, and
	 * {@see Panels.prototype.openCard} all route through this ONE place now, so `listToggle` fires
	 * exactly once per ACTUAL transition and stays silent on a call that finds the sidebar already
	 * in the requested state — re-opening an already-open sidebar (the common case for
	 * `openCard()`: most card opens happen with the list already showing) must NOT re-emit, or the
	 * mount would churn `addArea()`/`remove()` on every single card click.
	 *
	 * `width` is NOT the panel's own width (#168): it is the width of the strip the panel occupies
	 * measured from the STAGE's right edge, i.e. `offsetWidth + PANEL_GUTTER_PX` — the panels float
	 * 16px in from that edge now rather than sitting flush against it. The consumer is ymaps'
	 * `map.margin.addArea()`, which reserves from the map's edge inwards and knows nothing about
	 * our gap; reporting the bare `offsetWidth` would leave the reservation 16px short of the area
	 * actually covered, which is precisely the shape of the `ymaps-margin-area-needs-explicit-width`
	 * defect (a reservation that resolved and looked correct while standing for less than it should).
	 *
	 * Deliberately does NOT touch `is-card` — whether a transition ALSO changes which panel is
	 * showing (list vs. card) is each caller's own business (see their own docblocks), but whether
	 * the sidebar itself is showing at all is not, which is exactly the one thing this helper owns.
	 *
	 * @param {Panels}  self
	 * @param {boolean} open
	 * @returns {void}
	 */
	function setStageOpen( self, open ) {
		var wasOpen = self._stage.classList.contains( 'is-open' );

		// Manager mode (#710): the sidebar is permanent. Forced here, at the ONE place the open
		// state changes, so every route that would close it — `toggleList()`, a future caller —
		// lands on «still open» and, `wasOpen` being true since `render()`, emits nothing.
		if ( self._managerMode ) {
			open = true;
		}

		self._stage.classList.toggle( 'is-open', open );

		// The toggle's accessible name follows the state, because pressing it does the opposite
		// thing in each (#168): open → collapse back to the map, closed → open the drawer. This
		// is also what keeps WCAG 2.5.3 (Label in Name) satisfied once the mobile bar renders
		// «Показать карту» visibly — a fixed `drawerTitle` name would no longer contain the
		// visible text. Set OUTSIDE the `wasOpen === open` early return below on purpose: that
		// guard exists to stop `listToggle` re-firing, and the name must be correct even on a
		// call that changes nothing.
		if ( self._toggleEl ) {
			self._toggleEl.setAttribute( 'aria-label', text( self._config, open ? 'showMap' : 'drawerTitle' ) );
		}

		if ( wasOpen === open ) {
			return;
		}

		self._emit( 'listToggle', { open: open, width: self._listEl.offsetWidth + PANEL_GUTTER_PX } );
	}

	/**
	 * Flips the STAGE's open/closed state — routes through {@see setStageOpen}, which is what
	 * actually emits `listToggle` (unconditionally here, since a flip always changes the state by
	 * definition) with the new state plus the list's own current width, so a caller (the map
	 * provider) can size the map's margin to avoid the panel covering it.
	 *
	 * The open/closed state lives on `_stage`, not on `_listEl`/`_cardEl`
	 * independently — see the file's Task 6 note (D-6/П-7): `is-open` means
	 * "a right-hand panel is showing", `is-card` means "that panel is the
	 * card". Collapsing (`open` was true) always clears BOTH classes, so a
	 * card left open when the customer collapses the sidebar is dismissed
	 * along with it — before this, the card had its own independent
	 * `is-open` state and stayed on screen with no way to dismiss it once the
	 * toggle button (which sits on the list, not the card) slid away.
	 * Reopening always returns to the LIST, never back to the card that was
	 * showing when it got collapsed (`is-card` is never restored here).
	 *
	 * Round 2: `is-open` is no longer a purely visual/CSS concern — it is also what the mount
	 * learns about through `listToggle` (see {@see setStageOpen}) in order to reserve the map's
	 * margin, so getting the open state right here is now a correctness requirement for the
	 * camera, not just for what the customer sees.
	 *
	 * @returns {void}
	 */
	Panels.prototype.toggleList = function() {
		// Manager mode (#710): nothing to flip — the sidebar is permanent, and a collapse attempt
		// must not dismiss an open card as a side effect (the `is-card` removal below).
		if ( this._managerMode ) {
			return;
		}

		var wasOpen = this._stage.classList.contains( 'is-open' );
		var nextOpen = ! wasOpen;

		if ( ! nextOpen ) {
			setCardShown( this, false );
		}

		setStageOpen( this, nextOpen );
	};

	/**
	 * The strip the sidebar occupies measured from the STAGE's right edge — the same number
	 * {@see setStageOpen} reports in `listToggle`, for a caller that never gets that event:
	 * manager mode (#710) opens the sidebar in `render()`, before any listener exists, so the
	 * map's margin for it is reserved by asking here once the map is up, never by an emit. `0`
	 * before `render()` and in the closed state (nothing to reserve); a permanent sidebar is
	 * never closed, so a manager-mode caller always gets the real strip.
	 *
	 * @since 2.0.2
	 * @returns {number} pixels, `offsetWidth + PANEL_GUTTER_PX`, or `0`.
	 */
	Panels.prototype.getSidebarWidth = function() {
		if ( ! this._listEl || ! this._stage || ! this._stage.classList.contains( 'is-open' ) ) {
			return 0;
		}

		return this._listEl.offsetWidth + PANEL_GUTTER_PX;
	};

	/**
	 * Shows the list, DETERMINISTICALLY — unlike {@see toggleList}, which flips whatever is
	 * showing now, this always ends in the list state: `is-open` on, `is-card` off, whatever a
	 * card was showing dismissed.
	 *
	 * Exists for picking an address (spec V-6, D-6): "the sidebar opens automatically, sorted
	 * by distance from the searched address" is not conditional on nothing else being open. The
	 * mount's `setAnchor()` call re-sorts the list body, but does not touch which panel is
	 * VISIBLE — before this method existed, picking an address while a point's card happened to
	 * be open left that stale card on screen, with the newly-sorted list invisible behind it.
	 *
	 * Round 2: routes the open-state change through {@see setStageOpen}, so this now emits
	 * `listToggle {open:true}` exactly when it actually opens a closed sidebar (a search picking an
	 * address behind a closed sidebar is precisely the case that used to leave the map's margin
	 * unreserved), and stays silent when the sidebar was already open — dismissing a stale card
	 * while the sidebar itself stays open is not a margin change, so it must not re-fire.
	 *
	 * @since 2.0.2
	 * @returns {void}
	 */
	Panels.prototype.openList = function() {
		setCardShown( this, false );
		this._activeGroup = null;
		this._cardFocusIntent = null; // #171 — the card is gone; nothing left to restore focus into.

		setStageOpen( this, true );
	};

	/**
	 * Opens the card on one group, showing `pointId` when given (and found
	 * in the group), otherwise the group's first point. This is what a click
	 * on the SECOND point of a co-located list row must do — always the
	 * REQUESTED point, never always the first (spec).
	 *
	 * Adds BOTH `is-open` (via {@see setStageOpen}) and `is-card` to `_stage` — see
	 * {@see toggleList}'s docblock for why the open state lives there rather than on `_cardEl`
	 * itself: a single class removal (a sidebar collapse) then hides the
	 * card along with the list, instead of leaving it stranded on screen.
	 *
	 * `origin` (round 2, D6 — see the file docblock's revised `cardOpened` note) is REQUIRED at
	 * every internal call site in this file (the sidebar row builders pass `'list'`) and is
	 * carried verbatim into the `cardOpened` payload, unexamined — this method does not branch on
	 * it, it only threads it through for whoever is listening (the mount) to act on. A caller from
	 * outside this file (the mount, routing a marker click, a search pick, or "show nearest") is
	 * responsible for its own label; omitting it is not a crash, just an `undefined` `origin` in
	 * the payload, since jest exercises this method directly without a mount in the room.
	 *
	 * ORDERING IS LOAD-BEARING (round 2 coordinator fix): `listToggle` — via
	 * {@see setStageOpen}, fired only when a CLOSED sidebar is opening — is emitted BEFORE
	 * `cardOpened`, never after. The mount turns `listToggle` into `provider.setMargin()` and
	 * `cardOpened` into `provider.focusGroup()`; both handlers run synchronously off these two
	 * emits, so if `cardOpened` fired first, the camera would move BEFORE the map margin was
	 * reserved — the exact "point lands under the panel" defect this fix exists for, just moved
	 * one line later and harder to notice. DO NOT reorder these two emits, even to "tidy" the
	 * method into "state first, then business event" — that instinct is what would reintroduce
	 * the bug.
	 *
	 * @param {Object}        group
	 * @param {string|number} [pointId]
	 * @param {string}        [origin] `'marker'|'list'|'search'|'nearest'|'restore'` — see the file
	 *                                 docblock.
	 * @returns {void}
	 */
	Panels.prototype.openCard = function( group, pointId, origin ) {
		var index = 0;

		if ( undefined !== pointId && null !== pointId ) {
			for ( var i = 0; i < group.points.length; i++ ) {
				if ( String( group.points[ i ].id ) === String( pointId ) ) {
					index = i;
					break;
				}
			}
		}

		this._activeGroup = group;
		this._activeIndex = index;

		// listToggle (if the sidebar was closed) MUST land before cardOpened — see this method's
		// own "ORDERING IS LOAD-BEARING" docblock note above. Do not move this below the
		// `cardOpened` emit.
		setStageOpen( this, true );

		// Focus and the return-to row are decided on the list → card TRANSITION only: a redraw of a
		// card that is already showing (a re-open of the same point, a tab switch route) must not
		// yank focus out of whatever the customer is on inside it (#171).
		var cardWasShown = this._stage.classList.contains( 'is-card' );

		setCardShown( this, true );

		// EVERY route to a card passes through here — a marker click, a sidebar row, a search
		// result, "show the nearest" — so this is the one place a listener can learn that a point
		// became the subject, whoever asked. `origin` is what lets that listener (the mount) tell
		// the routes apart — see the file docblock's revised `cardOpened` note (D6): a marker click
		// only pans the camera, everything else zooms in, and the original "must behave
		// identically" sentence this replaced was wrong.
		//
		// Emitted BEFORE the card renders, in that order deliberately: the camera move is a
		// ~400ms animation and the card is synchronous DOM, so starting the flight first means
		// the two land together instead of the map lurching after the card is already readable.
		// Nothing here awaits the move — the card owes the viewport nothing.
		this._emit( 'cardOpened', { group: group, pointId: group.points[ index ].id, origin: origin } );

		renderCard( this );

		// A card opened from a LIST row (click or keyboard — one funnel): the row is covered the
		// moment `is-card` lands, so focus moves to the card's first control and the row is
		// remembered for `closeCard()` to return to (#1109). A keyboard search pick uses the
		// persistent search input because the result row is removed when picked (#1127).
		if ( ! cardWasShown ) {
			this._cardOpener = 'list' === origin
				? { groupKey: group.key, pointId: group.points[ index ].id }
				: ( 'search' === origin && this._searchPickViaKeyboard ? { search: true } : null );

			if ( 'list' === origin || ( 'search' === origin && this._searchPickViaKeyboard ) ) {
				focusCardEntry( this );
			}
		}
	};

	/**
	 * Closes the card, covering it back with the list (the card sits ABOVE
	 * the list at a higher `z-index` rather than replacing it — spec).
	 *
	 * Removes `is-card` ONLY — `is-open` is left alone, so the list (which
	 * was underneath the card the whole time) stays visible rather than
	 * closing the whole sidebar as a side effect of dismissing the card.
	 *
	 * @param {boolean} [restoreFocus] Whether to return focus to a search input opened by keyboard.
	 * @returns {void}
	 */
	Panels.prototype.closeCard = function( restoreFocus ) {
		hideHoursTip();

		var cardHadFocus = cardHoldsFocus( this );

		setCardShown( this, false );
		this._activeGroup = null;
		this._cardFocusIntent = null; // #171 — the card is gone; nothing left to restore focus into.

		// The card (and the control that was focused in it) is hidden now; hand focus back to the
		// persistent search input or the current list row, never a removed search result (#1109).
		if ( cardHadFocus ) {
			if ( this._cardOpener && this._cardOpener.search ) {
				if ( false !== restoreFocus ) {
					restoreSearchFocus( this );
				}
			} else {
				restoreListFocus( this );
			}
		}

		this._cardOpener = null;
	};

	/**
	 * Records the caller's currently selected point id, so a later
	 * `openCard()` (or an already-open card, re-rendered here) shows the
	 * CTA's `continueCheckout` label instead of `select` for that one point.
	 *
	 * Also rebuilds the list (Task 10): the sidebar row carries its own persistent `is-selected`
	 * marker, since the CTA's label flip alone is invisible once the customer scrolls the open
	 * card's row out of view. That rebuild is a FULL `renderListBody()` — up to {@see LIST_CAP}
	 * DOM nodes recreated and every row's click listener re-attached, just to move one class — and
	 * only runs once `render()` exists (`this.root`); called before that, this method still only
	 * updates `_selectedId` and, if a card is open, `renderCard()`.
	 *
	 * SKIPS THAT REBUILD WHEN THE NORMALIZED ID HASN'T ACTUALLY CHANGED (#172).
	 * `pickup-mount.js`'s restore pass (spec D-15) calls this method TWICE with the exact same
	 * value for one session open under `strategy: 'viewport'`: `alreadySelected` seeds
	 * `_selectedId` before the first fetch even starts, and `restoreSelection()` calls this again,
	 * once the map is ready, with the SAME id read off the SAME field — nothing about the
	 * selection moved between the two calls, so the second `renderListBody()` recreates every row
	 * only to reproduce the identical `is-selected` class the first render already painted. Every
	 * OTHER reason the list might need rebuilding already goes through its own method
	 * (`setVisible()` when the groups change, `setAnchor()` when the sort anchor moves, the type
	 * filter's own handler) — this method's contract is "reflect a selection CHANGE", and a
	 * repeated call carrying the CHANGED id (a customer picking a different row, or the mount's
	 * own restore call finding a DIFFERENT current value than what was seeded) still rebuilds
	 * exactly as before; only the no-op repeat is now free.
	 *
	 * `renderCard()` stays UNCONDITIONAL, gated only on `this._activeGroup`, never on whether the
	 * id changed — it is NOT redundant work the way the list rebuild is. Two real call paths rely
	 * on it running even when `_selectedId` itself did not just move in THIS call:
	 *
	 * - `pickup-mount.js`'s `finishSelection()` (a confirmed selection) clears the busy lock via
	 *   `setSelectionBusy( false )` — which reruns `renderCard()` against the STILL-OLD
	 *   `_selectedId` — BEFORE this method ever runs with the point's real id. This call is
	 *   therefore the one that actually flips the CTA from `confirming` to `continueCheckout`; it
	 *   never sees an "unchanged id" in that flow (the id is genuinely new), but the causality
	 *   matters here: it is proof this method's OWN `renderCard()` call, not
	 *   `setSelectionBusy()`'s, is what paints the label a customer actually sees, so it cannot be
	 *   the one gated.
	 * - `restoreSelection()` itself calls this method with a value already seeded, then opens the
	 *   card on that SAME id via `openCard()` — which calls `renderCard()` unconditionally on its
	 *   own, so the card is covered there regardless of what this method does. But a caller that
	 *   re-asserts the CTA state without going through `openCard()` (an already-open card, e.g. a
	 *   confirmation that lands while the customer is still looking at the same point) must not
	 *   silently stop working just because the id happens to already match.
	 *
	 * @param {string|number|null} id
	 * @returns {void}
	 */
	Panels.prototype.setSelectedId = function( id ) {
		var normalized = ( undefined !== id && null !== id ) ? String( id ) : null;
		var changed = normalized !== this._selectedId;

		this._selectedId = normalized;

		// The list carries the highlight too now (Task 10), so it must be rebuilt as well — not
		// only the card, which is all this method used to touch when `_selectedId` affected
		// nothing but the CTA's label. Guarded the same way `setAnchor()`/
		// `handleFilterCheckboxChange()` guard their own `renderList()` call: `self._listBodyEl`
		// does not exist before `render()` builds it, and `renderListBody()`'s `empty()` call has
		// no null-check, so an unconditional call here would throw for a caller that sets the
		// selection before the list has ever been rendered. `changed` is checked FIRST (see this
		// method's own docblock on #172) so a repeat call carrying the same id neither throws nor
		// rebuilds — both guards independently gate the SAME call, not two alternatives.
		if ( changed && this.root ) {
			renderList( this );
		}

		if ( this._activeGroup ) {
			renderCard( this );
		}
	};

	/**
	 * Marks a selection confirmation as in flight (or settled).
	 *
	 * Locking the card is not merely "do not click twice": it is what makes a SERVER-side
	 * ordering inversion impossible. Without it a customer can confirm point A, switch to B
	 * and confirm that too, B can reach the server first, and the server ends holding A while
	 * the browser shows B. A second request cannot leave while this is true.
	 *
	 * The stage's own `is-busy` is deliberately NOT reused: it is the "no data exists yet"
	 * state and hides the search and filter controls entirely (see `pickup.css`), which would
	 * make the search bar vanish under a customer who is merely confirming a point.
	 *
	 * The caller (Task 11's mount, wiring `dataSource.selectPoint()` — not this file, which has
	 * no network of its own) is expected to call `setSelectionBusy( true )` when a confirmation
	 * starts and `setSelectionBusy( false )` once it settles, on ALL THREE of its outcomes: the
	 * domain accepts the point, the domain refuses it, and — per spec D-9's staleness guard — an
	 * answer arrives for a point the card no longer shows and is discarded. This method does not
	 * track WHY it was called or guard against an unbalanced pair — the caller owns that
	 * discipline, same as {@see Panels.prototype.setBusy}'s own docblock note. Leaving a
	 * `true` unpaired locks every card this instance opens afterward, forever.
	 *
	 * A no-op on the class/re-render when called before `render()` — matching
	 * {@see Panels.prototype.setBusy}'s own guard shape — but `_selectionBusy` itself is always
	 * tracked, so a card opened later still starts locked if the flag was set early.
	 *
	 * @since 2.0.2
	 *
	 * @param {boolean} busy
	 * @returns {void}
	 */
	Panels.prototype.setSelectionBusy = function( busy ) {
		this._selectionBusy = !! busy;

		if ( this._cardEl ) {
			this._cardEl.classList.toggle( 'is-locked', this._selectionBusy );
		}

		if ( this._activeGroup ) {
			renderCard( this );
		}
	};

	/**
	 * Marks the viewport strategy's lazy detail fetch (issue #219) as in flight — or settled —
	 * FOR THE POINT THE CARD CURRENTLY SHOWS (issue #223). While that fetch is running, the card
	 * is still displaying the sparse listing's permissive-by-omission verdict, which is exactly
	 * what the fetch is on its way to maybe overturn; the CTA locks for that window so the
	 * customer cannot confirm a point on a verdict already known to be provisional.
	 *
	 * A SEPARATE flag from {@see Panels.prototype.setSelectionBusy}, DELIBERATELY not folded into
	 * it, even though both end up disabling the same CTA: the two states answer different
	 * questions ("is the server confirming this point right now" vs "are we still finding out
	 * whether this point is even offerable"), and — unlike the ONE confirmation this file ever
	 * has in flight at a time — they CAN be true together on the SAME card. `pickup-mount.js`'s
	 * own `refreshCheckout()` holds `setSelectionBusy( true )` on the still-open card while a
	 * POST-confirmation checkout totals refresh is in flight (accepted-but-not-closed, spec
	 * §5.2); if the customer opens a DIFFERENT point's card during that same window, a fresh
	 * viewport detail fetch starts for it and this flag goes true too — two independent locks on
	 * one `panels` instance, live at once, for two unrelated reasons. A single shared boolean
	 * cannot represent "both reasons are live" without one release wrongly unlocking the CTA the
	 * other still needs held — the exact defect class the whole #225 investigation this fix
	 * belongs to is about. `pickup-mount.js` mirrors this split with two independent lock owners
	 * (`pendingSelectionToken` / `verdictPendingPointId`), each released only by whoever ends ITS
	 * OWN ownership.
	 *
	 * The card's `is-verdict-pending` class is a state marker for CSS/tests, kept separate from
	 * `is-locked` (the confirmation lock's own overlay-bearing class, see `setSelectionBusy()`
	 * above) — this state does not cover the card with a click-blocking sheet the way `is-locked`
	 * does. The CTA itself reuses the EXISTING `.woodev-pickup-card__cta.is-busy` spinner/disabled
	 * treatment {@see buildCardFooter} already applies for a confirmation — a card-local signal,
	 * not a new spinner competing with the shared background-load indicator ({@see
	 * Panels.prototype.setLoading}, issues #222/#224) that already counts this same fetch globally.
	 *
	 * @since 2.0.2
	 *
	 * @param {boolean} pending
	 * @returns {void}
	 */
	Panels.prototype.setVerdictPending = function( pending ) {
		this._verdictPending = !! pending;

		if ( this._cardEl ) {
			this._cardEl.classList.toggle( 'is-verdict-pending', this._verdictPending );
		}

		if ( this._activeGroup ) {
			renderCard( this );
		}
	};

	/**
	 * Whether `self._activeGroup` is one of the objects in `self._groups` right now — by
	 * REFERENCE, not by `key`. Reference equality is the correct test given
	 * {@see Panels.prototype.setVisible}'s own healing pass: a `key` match there repoints
	 * `_activeGroup` at the FRESH object from the new `_groups`, so after that call "same key" and
	 * "same object" always agree; the only way they can legitimately disagree afterwards is the
	 * panned-out case `setVisible()` deliberately leaves unrepointed — exactly the case this
	 * helper exists to detect for {@see Panels.prototype.updatePoint}/
	 * {@see Panels.prototype.setPointVerdict}, so a write meant for the card's held point does not
	 * silently land nowhere once that point's group has left `_groups` entirely.
	 *
	 * @since 2.0.2
	 * @param {Panels} self
	 * @returns {boolean}
	 */
	function activeGroupInGroups( self ) {
		for ( var i = 0; i < self._groups.length; i++ ) {
			if ( self._groups[ i ] === self._activeGroup ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Writes one verdict onto one point object — the mutation {@see Panels.prototype.setPointVerdict}
	 * applies, factored out so it can run against BOTH `_groups` and a panned-out `_activeGroup`
	 * without duplicating the shape it writes.
	 *
	 * @since 2.0.2
	 * @param {Object}                                     point
	 * @param {{allowed: boolean, reason: (string|null)}} verdict
	 * @returns {void}
	 */
	function applyVerdict( point, verdict ) {
		point.selectable = {
			allowed: !! verdict.allowed,
			reason: 'string' === typeof verdict.reason ? verdict.reason : null,
		};
	}

	/**
	 * Records a domain verdict against one point, so a refusal SURVIVES a card re-render (spec
	 * D-6/D-7). The framework's own fetch-time `selectable` verdict ({@see Constraint_Checker})
	 * is deliberately permissive about data a carrier's list response omits — a selection
	 * confirmation is where the real answer arrives. Writing it into the point object
	 * `self._groups` already holds needs no new rendering path: {@see buildCardFooter} already
	 * draws a warning and a dead CTA whenever `selectable.allowed === false`, so this render and
	 * every later one do the right thing on their own.
	 *
	 * Deliberately NOT reflected in the sidebar row (spec D-8): the list has no notion of a
	 * blocked point today, and giving it one would be new UI surface with new states.
	 *
	 * A no-op on the current card's DOM when the verdict's point is not the one currently
	 * shown — the write still lands on the held point, and the next `openCard()`/tab switch to
	 * it will read it correctly.
	 *
	 * ALSO WRITES `_activeGroup` DIRECTLY WHEN IT HAS PANNED OUT OF `_groups` (measured #225/#223
	 * belt-and-braces): {@see Panels.prototype.setVisible}'s own identity-healing pass
	 * deliberately leaves a panned-out `_activeGroup` unrepointed, so the loop over `_groups`
	 * below never reaches its point at all in that case — a refusal that lands while the card is
	 * showing a point outside the current viewport would otherwise be silently discarded, exactly
	 * the defect this whole fix exists for. {@see activeGroupInGroups} tells the two cases apart;
	 * when `_activeGroup` IS one of `_groups`, the loop below already covers it and this does not
	 * run a second time.
	 *
	 * @since 2.0.2
	 *
	 * @param {string|number}                             pointId
	 * @param {{allowed: boolean, reason: (string|null)}} verdict
	 * @returns {void}
	 */
	Panels.prototype.setPointVerdict = function( pointId, verdict ) {
		var id = String( pointId );

		this._groups.forEach( function( group ) {
			group.points.forEach( function( point ) {
				if ( String( point.id ) === id ) {
					applyVerdict( point, verdict );
				}
			} );
		} );

		if ( this._activeGroup && ! activeGroupInGroups( this ) ) {
			this._activeGroup.points.forEach( function( point ) {
				if ( String( point.id ) === id ) {
					applyVerdict( point, verdict );
				}
			} );
		}

		if ( this._activeGroup ) {
			renderCard( this );
		}
	};

	/**
	 * Merges a fuller record over a point this instance already holds — the landing half of the
	 * viewport strategy's lazy detail fetch (issue #219).
	 *
	 * A `STRATEGY_VIEWPORT` source is explicitly allowed to answer `fetch_points()` SPARSELY:
	 * the constraint inputs (`accepts_cod`, `max_weight`) and any display field a bbox listing
	 * omits arrive only from `fetch_details()`. `Pickup_Controller::get_point_data()` returns the
	 * SAME shape as a listing entry — `to_browser_array()` plus a freshly computed `selectable`
	 * — so this merges rather than parses: whatever the server sent wins, field by field.
	 *
	 * MUTATES IN PLACE rather than swapping the object, which is load-bearing: the point objects
	 * inside `this._groups` are the very objects the map provider also holds (see
	 * {@see Panels.prototype.setVisible}'s note — `panels` keeps no private copy). Replacing one
	 * would leave every other holder pointing at the old sparse record.
	 *
	 * `id` is never overwritten, whatever the payload says. A details response carrying a
	 * different id is a server/domain bug, and letting it through would silently re-key a point
	 * inside a group — the one corruption this method could cause that nothing downstream would
	 * detect.
	 *
	 * ALSO WRITES `_activeGroup` DIRECTLY WHEN IT HAS PANNED OUT OF `_groups` — same
	 * belt-and-braces reasoning as {@see Panels.prototype.setPointVerdict}'s own note (measured
	 * #225): {@see Panels.prototype.setVisible}'s identity-healing pass deliberately leaves a
	 * panned-out `_activeGroup` unrepointed, so the loop over `_groups` below never reaches its
	 * point. `found` is shared across both loops on purpose — a hit in EITHER one means the
	 * merge landed somewhere real and the card is worth re-rendering; {@see activeGroupInGroups}
	 * guards the second loop so an `_activeGroup` that IS already covered by `_groups` is never
	 * walked (and therefore never merged) twice.
	 *
	 * @since 2.0.2
	 *
	 * @param {string|number} pointId
	 * @param {Object}        fields the fuller record, in the same shape a listing point has.
	 * @returns {void}
	 */
	Panels.prototype.updatePoint = function( pointId, fields ) {
		if ( ! fields || 'object' !== typeof fields ) {
			return;
		}

		var id = String( pointId );
		var found = false;

		this._groups.forEach( function( group ) {
			group.points.forEach( function( point ) {
				if ( String( point.id ) !== id ) {
					return;
				}

				found = true;

				Object.keys( fields ).forEach( function( key ) {
					if ( 'id' !== key ) {
						point[ key ] = fields[ key ];
					}
				} );
			} );
		} );

		if ( this._activeGroup && ! activeGroupInGroups( this ) ) {
			this._activeGroup.points.forEach( function( point ) {
				if ( String( point.id ) !== id ) {
					return;
				}

				found = true;

				Object.keys( fields ).forEach( function( key ) {
					if ( 'id' !== key ) {
						point[ key ] = fields[ key ];
					}
				} );
			} );
		}

		if ( found && this._activeGroup ) {
			renderCard( this );
		}
	};

	/**
	 * Shows a TRANSIENT selection failure — a dropped request, a timeout, a stale page — in the
	 * card's existing `.woodev-pickup-card__warning` slot (spec D-6/D-7). Deliberately NOT
	 * stored anywhere, unlike {@see Panels.prototype.setPointVerdict}: nothing about the point
	 * was refused, so the very next render (a re-render, a tab switch, a card close/reopen)
	 * must forget this message entirely and leave the CTA alive. Conflating the two would grey
	 * out a perfectly good point because one request happened to drop.
	 *
	 * A no-op when called before `render()` (no card element exists yet) or before any card has
	 * been opened (no footer to append into) — matching
	 * {@see Panels.prototype.setSelectionBusy}'s own guard shape.
	 *
	 * @since 2.0.2
	 *
	 * @param {string} message already-resolved text — the caller owns the i18n lookup.
	 * @returns {void}
	 */
	Panels.prototype.showSelectionError = function( message ) {
		if ( ! this._cardEl ) {
			return;
		}

		var footer = this._cardEl.querySelector( '.woodev-pickup-card__footer' );

		if ( ! footer ) {
			return;
		}

		var existing = footer.querySelector( '.woodev-pickup-card__warning' );

		if ( existing ) {
			existing.textContent = message;

			return;
		}

		var warning = document.createElement( 'div' );
		warning.className = 'woodev-pickup-card__warning';
		warning.textContent = message;
		footer.insertBefore( warning, footer.firstChild );
	};

	/**
	 * Tears the panels down: cancels anything pending and drops every listener.
	 *
	 * The picker is destroyed and rebuilt on every reopen, and the search debounce outlives the
	 * DOM it belongs to — a customer who types three characters and closes the dialog inside the
	 * debounce window leaves a timer that fires against a dead instance, keeping it (and its whole
	 * element tree) alive until it does. Dropping the listener map matters for the same reason:
	 * the mount registers fresh callbacks on the new instance every time, and a retained old
	 * instance would answer with the previous session's closures.
	 *
	 * Round 3 (defect B) adds a second "outlives its instance" hazard of the exact same shape:
	 * {@see ensureFilterEl}'s outside-click listener is attached to `document`, not to an element
	 * this instance owns, so removing the stage from the DOM does NOT remove it the way every
	 * other listener in this file is removed for free — it must be un-registered by the same
	 * function reference this stores on `_filterOutsideClickHandler`, or it keeps calling
	 * `closeFilterMenu()` against a dead instance's detached menu on every future click anywhere
	 * in the document, for as long as the page lives. Round 4 adds a THIRD one of the identical
	 * shape: {@see Panels.prototype.buildSearchLayout}'s own `_searchOutsideClickHandler` for the
	 * search results box, removed the same way for the same reason.
	 *
	 * Idempotent, and safe to call before `render()` ever ran.
	 *
	 * @since 2.0.2
	 * @returns {void}
	 */
	Panels.prototype.destroy = function() {
		hideHoursTip();

		if ( this._searchTimer ) {
			window.clearTimeout( this._searchTimer );
			this._searchTimer = null;
		}

		if ( this._searchOutsideClickHandler ) {
			document.removeEventListener( 'click', this._searchOutsideClickHandler );
			this._searchOutsideClickHandler = null;
		}

		if ( this._filterOutsideClickHandler ) {
			document.removeEventListener( 'click', this._filterOutsideClickHandler );
			this._filterOutsideClickHandler = null;
		}

		this._listeners = {};

		if ( this._stage && this._stage.parentNode ) {
			this._stage.parentNode.removeChild( this._stage );
		}
	};

	// -------------------------------------------------------------------------
	// UMD-ish dual export
	// -------------------------------------------------------------------------

	// Browser global
	if ( 'undefined' !== typeof window ) {
		window.WoodevPickupPanels = Panels;
	}

	// CommonJS (jest)
	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = Panels;
	}

}() );
