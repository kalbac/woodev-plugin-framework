/**
 * Wire shapes of the action routes, as `Woodev\Framework\Admin\Records\Action_Response` sends them
 * (`POST R/actions/{action}/preview` and `POST R/actions/{action}`), read from that class and not recalled.
 *
 * @package woodev-plugin-framework
 */

import type { ActionDescriptor, ActionField, AdminRecord, MatchingQuery, Messages, Option } from '../types';

export type GroupKind = 'skipped' | 'failed' | 'warning';

/** One reason, written by the server: how many rows it touched, what to do about it, a few examples. */
export interface ReportGroup {
	kind: GroupKind;
	reason: string;
	count: number;
	fix_label: string;
	fix_url: string;
	examples: string[];
}

export interface ActionScope {
	type: 'selection' | 'account';
	/** Says how far the action reaches; for an account-wide action it is never empty. */
	sentence: string;
}

export interface PreviewResponse {
	action: string;
	scope: ActionScope;
	requested: number;
	eligible: number;
	skipped: number;
	warnings: string[];
	groups: ReportGroup[];
	messages: Messages;
	fields: ActionField[];
	confirm_label: string;
	can_apply: boolean;
	/** The server counted nothing for these tiles (a by-filter plan, a background run's button): show the sentences only. */
	counts_hidden?: boolean;
}

/** Derived by the server from the counts: a partial result is never reported as done. */
export type ApplyStatus = 'done' | 'partial' | 'queued' | 'failed';

export interface DownloadTarget {
	url: string;
	filename: string;
	/** The origins the server serves this site from (the front end and the admin may differ); the guard's allowlist. */
	origins: string[];
	/** The address is a page to show rather than a file to save: it opens in a new tab, so the table stays. */
	open?: boolean;
}

export interface ApplyResponse {
	status: ApplyStatus;
	rows: AdminRecord[];
	removed_ids: string[];
	requested: number;
	accepted: number;
	skipped: number;
	failed: number;
	groups: ReportGroup[];
	messages: Messages;
	download?: DownloadTarget;
	/** The background run an «every row under the filter» apply started. */
	run?: ApplyRun;
	/** As in {@link PreviewResponse.counts_hidden}. */
	counts_hidden?: boolean;
}

export interface ApplyRun {
	id: string;
	products_total: number;
}

export interface FieldOptionsPage {
	options: Option[];
	next_cursor: string | null;
}

/** What an action works on: ticked rows, or every row under a filter. Account actions send an empty id list. */
export type ActionTarget = string[] | { matching: MatchingQuery };

/** What the form holds for one field; the server types it again. */
export type FieldValue = string | boolean | string[];
export type Payload = Record< string, FieldValue >;

export type { ActionDescriptor, MatchingQuery };
