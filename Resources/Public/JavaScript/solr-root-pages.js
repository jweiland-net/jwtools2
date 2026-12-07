import AjaxRequest from '@typo3/core/ajax/ajax-request.js';

/**
 * Module: @jweiland/jwtools2/solr-root-pages
 *
 * Shared helpers for all loops over root pages in the Solr backend module
 * (@jweiland/jwtools2/solr-backend-module and @jweiland/jwtools2/clear-full-index).
 *
 * Every endpoint answers per root page with one of:
 *   - {success: 1, ...}                                   done
 *   - {success: 1, skipped: true, reason: '', message: ''} root page is no usable Solr site
 *   - {success: 0, message: ''}                           real error
 * A skipped root page never stops a loop.
 */
const LABEL_PREFIX = 'mod.solr.js.';

/**
 * Stop a loop at the first real error (PHP/HTTP error or "success: 0").
 * Set to false to mark the failed row and continue with the next root page;
 * the callers then report the number of failed root pages.
 */
export const STOP_ON_ERROR = true;

/**
 * Root pages per request when loading index queue configuration names.
 * The server accepts at most 50 per request.
 */
export const CONFIGURATION_NAMES_BATCH_SIZE = 20;

export class RootPageLoopError extends Error {
  constructor(rootPageUid, message, counts) {
    super(message);
    this.rootPageUid = rootPageUid;
    this.counts = counts;
  }
}

export function label(key, ...values) {
  let text = window.TYPO3?.lang?.[LABEL_PREFIX + key] || key;
  values.forEach((value) => {
    text = text.replace('%s', () => String(value));
  });
  return text;
}

export function getRootPageUid(row) {
  return row.querySelector('.rootPageUid')?.dataset.rootPageUid || '';
}

/**
 * Strict check: the create endpoint uses "skipped" as list of configuration names, too.
 */
export function isSkippedResponse(data) {
  return data?.skipped === true;
}

/**
 * AjaxRequest rejects with an AjaxResponse on HTTP errors, which is no Error instance.
 */
export function getErrorMessage(error) {
  if (error instanceof Error && error.message !== '') {
    return error.message;
  }
  const status = error?.response?.status;
  return status ? `HTTP ${status}` : 'Request failed';
}

/**
 * @param {Object} counts {done, skipped, failed}
 */
export function formatCounts(counts) {
  return counts.failed > 0
    ? label('notification.countsWithErrors', counts.done, counts.skipped, counts.failed)
    : label('notification.counts', counts.done, counts.skipped);
}

/**
 * POST the payload to the given AJAX route. Array values are appended one by one,
 * so the keys have to end with "[]" (e.g. "configurationNames[]").
 */
export async function postToRoute(route, payload) {
  const formData = new FormData();
  Object.entries(payload).forEach(([key, value]) => {
    (Array.isArray(value) ? value : [value]).forEach((item) => formData.append(key, item));
  });

  const response = await new AjaxRequest(TYPO3.settings.ajaxUrls[route]).post(formData);
  const data = await response.resolve('json');
  if (!data?.success) {
    throw new Error(data?.message || 'Request failed');
  }

  return data;
}

/**
 * Process the given rows one after another to keep the server load low.
 *
 * @param {HTMLElement[]} rows Rows containing a ".rootPageUid" cell
 * @param {Object} options {route, payload, onStart, onDone, onSkipped, onError}
 * @returns {Promise<Object>} counts {done, skipped, failed}
 * @throws {RootPageLoopError} on the first real error if STOP_ON_ERROR is set
 */
export async function processRootPages(rows, options) {
  const counts = { done: 0, skipped: 0, failed: 0 };
  for (const row of rows) {
    const rootPageUid = getRootPageUid(row);
    options.onStart?.(row);
    let data;
    try {
      data = await postToRoute(options.route, { ...options.payload, rootPageUid });
    } catch (error) {
      counts.failed += 1;
      options.onError?.(row, error);
      if (STOP_ON_ERROR) {
        throw new RootPageLoopError(rootPageUid, getErrorMessage(error), counts);
      }
      continue;
    }
    countAndNotify(row, data, counts, options);
  }

  return counts;
}

function countAndNotify(row, data, counts, options) {
  if (isSkippedResponse(data)) {
    counts.skipped += 1;
    options.onSkipped?.(row, data);
    return;
  }
  counts.done += 1;
  options.onDone?.(row, data);
}

/**
 * Loads the enabled index queue configuration names of the given root pages in batches.
 * Building them needs TypoScript of each site, so they are not rendered on page load.
 *
 * @param {string[]} rootPageUids In display order (sorted by UID)
 * @param {Function} onProgress Called with (processed, total) after each batch
 * @returns {Promise<Object>} {configurationNames: union in order of first occurrence, sites: per root page}
 */
export async function loadConfigurationNames(rootPageUids, onProgress = () => {}) {
  const configurationNames = [];
  const sites = [];
  for (let offset = 0; offset < rootPageUids.length; offset += CONFIGURATION_NAMES_BATCH_SIZE) {
    const batch = rootPageUids.slice(offset, offset + CONFIGURATION_NAMES_BATCH_SIZE);
    const data = await postToRoute('jwtools2_getSolrConfigurationNames', { 'rootPageUids[]': batch });
    (Array.isArray(data.sites) ? data.sites : []).forEach((site) => {
      sites.push(site);
      (Array.isArray(site.configurationNames) ? site.configurationNames : []).forEach((name) => {
        if (!configurationNames.includes(name)) {
          configurationNames.push(name);
        }
      });
    });
    onProgress(Math.min(offset + batch.length, rootPageUids.length), rootPageUids.length);
  }

  return { configurationNames, sites };
}

/**
 * Neutral badge for a skipped root page. The reason code is kept as title.
 */
export function createSkippedBadge(data) {
  const badge = document.createElement('span');
  badge.className = 'badge badge-default';
  badge.textContent = label('status.skipped', data?.message || data?.reason || '');
  badge.title = data?.reason || '';
  return badge;
}
