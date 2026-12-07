import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import Notification from '@typo3/backend/notification.js';
import { BUSY_ATTRIBUTE, BUSY_EVENT } from '@jweiland/jwtools2/clear-index-form.js';

const LABEL_PREFIX = 'mod.solr.js.';

/**
 * Module: @jweiland/jwtools2/clear-full-index
 *
 * Clears the selected index entries of all root pages listed in the table.
 * Root pages are processed one after another (one AJAX request per root page),
 * so a single request never has to clear all root pages within
 * max_execution_time.
 *
 * The submit button is owned by @jweiland/jwtools2/clear-index-form.js
 * (enabled only with a complete selection). While a run is active, this module
 * marks the form as busy and dispatches BUSY_EVENT, so the selection guard
 * keeps the button disabled and re-evaluates it once the run has finished.
 */
class ClearFullIndex {
  constructor() {
    this.form = document.getElementById('clearFullIndexForm');
    this.button = document.getElementById('clearFullIndex');
    this.isRunning = false;

    if (this.form) {
      // Covers button clicks and submitting via Enter key
      this.form.addEventListener('submit', (event) => {
        event.preventDefault();
        this.start();
      });
    }
  }

  async start() {
    if (this.isRunning) {
      return;
    }

    const configurationNames = this.getCheckedValues('input.configurationNames:checked');
    const clear = this.getCheckedValues('input.clear:checked');
    if (configurationNames.length === 0 || clear.length === 0) {
      Notification.warning(this.label('notification.error.title'), this.label('clearFullIndex.selectionMissing'));
      return;
    }

    this.setRunning(true);
    try {
      await this.processRows(this.getRows(), { configurationNames, clear });
      Notification.success(this.label('notification.success.title'), this.label('clearFullIndex.notification.success'));
    } catch (error) {
      Notification.error(this.label('notification.error.title'), error.message);
    } finally {
      this.setRunning(false);
    }
  }

  /**
   * Process rows sequentially. Stops at the first failing root page.
   */
  async processRows(rows, payload) {
    for (const row of rows) {
      const rootPageUid = row.querySelector('.rootPageUid').dataset.rootPageUid;
      this.renderStatus(row, 'badge badge-info', this.label('clearFullIndex.status.running'));
      try {
        await this.clearRow(rootPageUid, payload);
      } catch (error) {
        this.renderStatus(row, 'badge badge-danger', this.label('clearFullIndex.status.failed'));
        throw new Error(this.label('clearFullIndex.notification.error', rootPageUid, error?.message || 'Request failed'));
      }
      this.renderStatus(row, 'badge badge-success', this.label('clearFullIndex.status.cleared'));
    }
  }

  async clearRow(rootPageUid, payload) {
    const formData = new FormData();
    formData.append('rootPageUid', rootPageUid);
    // Array values must be sent as "name[]", otherwise PHP receives one comma separated string
    payload.configurationNames.forEach((name) => formData.append('configurationNames[]', name));
    payload.clear.forEach((target) => formData.append('clear[]', target));

    const response = await new AjaxRequest(TYPO3.settings.ajaxUrls.jwtools2_clearIndex).post(formData);
    const data = await response.resolve('json');
    if (!data?.success) {
      throw new Error(data?.message || 'Request failed');
    }

    return data;
  }

  getRows() {
    return Array.from(document.querySelectorAll('table > tbody > tr'))
      .filter((row) => row.querySelector('.rootPageUid'));
  }

  getCheckedValues(selector) {
    return Array.from(document.querySelectorAll(selector)).map((input) => input.value);
  }

  renderStatus(row, className, text) {
    const status = row.querySelector('.status');
    const badge = document.createElement('span');
    badge.className = className;
    badge.textContent = text;
    status.replaceChildren(badge);
    status.style.display = 'block';
  }

  setRunning(isRunning) {
    this.isRunning = isRunning;
    if (this.button) {
      // Fallback for a missing selection guard. The guard overrides it via BUSY_EVENT.
      this.button.disabled = isRunning;
    }
    if (isRunning) {
      this.form.setAttribute(BUSY_ATTRIBUTE, 'true');
    } else {
      this.form.removeAttribute(BUSY_ATTRIBUTE);
    }
    this.form.dispatchEvent(new CustomEvent(BUSY_EVENT, { detail: { isBusy: isRunning } }));
  }

  label(key, ...values) {
    let text = window.TYPO3?.lang?.[LABEL_PREFIX + key] || key;
    values.forEach((value) => {
      text = text.replace('%s', () => String(value));
    });
    return text;
  }
}

new ClearFullIndex();
