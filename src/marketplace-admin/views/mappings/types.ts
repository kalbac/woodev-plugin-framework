/**
 * Shapes of what the mappings REST routes return (`Mappings_Controller`). The view holds no copy: every sentence is in
 * `messages`, every option list arrives from PHP.
 *
 * @package woodev-plugin-framework
 */

export interface Option {
	value: string;
	label: string;
}

/** The sentences of the view by key (`View_Config::messages()`). */
export type Messages = Record< string, string >;

export interface ShopCategory {
	id: number;
	label: string;
	/** The mapping that already holds this category, if any. */
	mapping_id: number | null;
	mapping_name: string;
}

export interface MappingSummary {
	id: number;
	name: string;
	terms: number[];
	category_label: string;
	profile_id: number | null;
	products: number;
}

export interface ProfileSummary {
	id: number;
	name: string;
	mappings: number;
	/** What the profile sets, one merchant's word per group; empty for a profile with nothing set. */
	properties: string[];
	/** The names of the mappings that choose the profile. */
	used_in: string[];
}

export interface SourceSetting {
	setting: string;
	title: string;
	kinds: Option[];
	default: string;
	/** The kind that names a product meta key. */
	custom: string;
}

export interface ProfileForm {
	sources: SourceSetting[];
	vat_rates: Option[];
	weight_units: Option[];
	dimension_units: Option[];
	/** Label of the marketplace's own currency rule; null when it has none. */
	currency_field: string | null;
	/** Whether the marketplace uses a minimum price floor; defaults to true when absent. */
	has_min_price?: boolean;
	price: Record< 'base' | 'markup_kind' | 'rounding' | 'old_price_rule', Option[] >;
}

export interface MappingsState {
	messages: Messages;
	mappings: MappingSummary[];
	profiles: ProfileSummary[];
	shop_categories: ShopCategory[];
	product_fields: Option[];
	/** The shop's global attributes by name; the value is the stored taxonomy (`pa_color`). */
	wc_attributes?: Option[];
	profile_form: ProfileForm;
	categories_loaded: boolean;
	/** Whether the adapter can say which article a new card gets (`Article_Preview`). */
	article_preview?: boolean;
}

export interface CategoryChoice {
	key: string;
	label: string;
}

export interface MappingCategory extends CategoryChoice {
	/** False when the marketplace no longer offers the saved category. */
	available: boolean;
}

export interface AttributeSource {
	source: string;
	value: string;
	key: string;
	dictionary_value_id: string;
}

export interface FieldGroup {
	operator: 'and' | 'or';
	pairs: Array< {
		field: string;
		operator: 'value' | 'filled' | 'empty';
		values?: string[];
	} >;
}

export interface AttributeRow {
	id: string;
	name: string;
	required: boolean;
	type: string;
	dictionary: boolean;
	multi: boolean;
	unit: string | null;
	source: AttributeSource;
	rules?: Partial< Record< 'visible' | 'hidden' | 'required', FieldGroup > >;
}

export interface MappingDetail {
	id: number;
	name: string;
	terms: number[];
	profile_id: number | null;
	category: MappingCategory | null;
	attributes: AttributeRow[];
}

export type ProfileValues = Record< string, string | boolean >;

export interface ProfileDetail {
	id: number;
	name: string;
	values: ProfileValues;
}

export interface DictionaryValue {
	id: number;
	text: string;
	name: string;
}

export interface CheckStep {
	done: boolean;
	next_offset: number;
	groups: Array< { text: string; count: number } >;
	text: string;
}

/** A product without a card and the articles its units would get. */
export interface ArticleProduct {
	id: number;
	name: string;
	/** The product's edit screen; '' when the user cannot edit it. */
	url: string;
	/**
	 * `article` is '' when it cannot be worked out; `note` says why it is not simply what this mapping gives (the product's own
	 * setting, or the accounts disagreeing), '' otherwise; `variations` is '' for a product without variations.
	 */
	articles: Array< { article: string; note: string; variations: string } >;
}

/** Where a read of the articles starts: products read in full, and units already read of the one after them. */
export interface ArticlesCursor {
	offset: number;
	skip: number;
}

/** One bounded read: its first product may be the last one of the read before, continued. */
export interface ArticlesStep {
	products: ArticleProduct[];
	/** Null once every product of the mapping has been read. */
	next: ArticlesCursor | null;
}

export interface SaveResult {
	id: number;
	notices: string[];
}
