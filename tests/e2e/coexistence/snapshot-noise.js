/**
 * The options the rig rewrites by itself while a spec runs: runtime counters of the plugins and the framework, not
 * configuration. A whole-rig snapshot (`matrix-helpers.js` → `rigSnapshot()`) leaves them out, or its `afterAll` comparison
 * reports a «difference» after a run in which every check passed (#1823).
 */
const SELF_MOVING_OPTIONS = [
	// Russian Post: the request gate's quota counters, tile / detail caches and back-off records.
	/^woodev_wc_russian_post_gate_/,
	// Range shipping: one DaData call counter per day.
	/^woodev_range_rate_calls_/,
	// Ozon Delivery: the cursor of its background catalogue sync.
	/^woodev_ozon_delivery_catalogue_sync$/,
	// Framework, marketplace plugins: when each account's orders were last polled (`Posting_Poll_Times`).
	/^woodev_.+_postings_polled$/,
	// Framework: the analytics cache version, bumped when an order changes.
	/^woodev_shipping_analytics_version$/,
];

/** @param {string} name Option name. */
const isSelfMovingOption = ( name ) => SELF_MOVING_OPTIONS.some( ( pattern ) => pattern.test( name ) );

/**
 * @param {Record<string, string>} snapshot Keys as `rigSnapshot()` builds them: `option:<name>`, `zone-method:<id>`, …
 * @returns {Record<string, string>} The snapshot without the self-moving options.
 */
const withoutSelfMovingOptions = ( snapshot ) =>
	Object.fromEntries( Object.entries( snapshot ).filter( ( [ key ] ) => ! ( key.startsWith( 'option:' ) && isSelfMovingOption( key.slice( 'option:'.length ) ) ) ) );

module.exports = { isSelfMovingOption, withoutSelfMovingOptions };
