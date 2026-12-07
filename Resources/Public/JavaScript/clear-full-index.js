import Notification from '@typo3/backend/notification.js';
import { BUSY_ATTRIBUTE, BUSY_EVENT } from '@jweiland/jwtools2/clear-index-form.js';
import {
  RootPageLoopError,
  createSkippedBadge,
  formatCounts,
  getErrorMessage,
  getRootPageUid,
  label,
  loadConfigurationNames,
  processRootPages,
} from '@jweiland/jwtools2/solr-root-pages.js';

/**
 * Module: @jweiland/jwtools2/clear-full-index
 *
 * Clears the selected index entries of all root pages listed in the table.
 * Root pages are processed one after another (one AJAX request per root page),
 * so a single request never has to clear all root pages within
 * max_execution_time. Root pages without usable Solr configuration are
 * skipped, a real error stops the run (see STOP_ON_ERROR in solr-root-pages.js).
 *
 * Step 1 (the union of the index queue configurations of all root pages)
 * needs TypoScript of every site. It is not rendered on page load, but loaded
 * here in batches and rendered as checkboxes with class "configurationNames".
 *
 * The submit button is owned by @jweiland/jwtools2/clear-index-form.js
 * (enabled only with a complete selection). While configurations are loaded
 * or a run is active, this module marks the form as busy and dispatches
 * BUSY_EVENT, so the selection guard keeps the button disabled and
 * re-evaluates it (including the new checkboxes) once that has finished.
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
      this.loadConfigurations();
    }
  }

  async loadConfigurations() {
    const state = this.form.querySelector('[data-clear-index-role="configurations-state"]');
    const list = this.form.querySelector('[data-clear-index-role="configurations-list"]');
    if (!state || !list) {
      return;
    }

    this.setRunning(true);
    try {
      const rootPageUids = this.getRows().map(getRootPageUid);
      const progress = state.querySelector('[data-clear-index-role="configurations-progress"]') || state;
      const result = await loadConfigurationNames(rootPageUids, (processed, total) => {
        progress.textContent = label('configurationNames.loading', processed, total);
      });
      this.renderConfigurations(state, list, result.configurationNames);
    } catch (error) {
      this.renderState(state, 'alert alert-danger mb-0', label('configurationNames.error', getErrorMessage(error)));
    } finally {
      this.setRunning(false);
    }
  }

  renderConfigurations(state, list, configurationNames) {
    if (configurationNames.length === 0) {
      this.renderState(state, 'text-variant mb-0', label('indexQueueModal.noConfigurations'));
      return;
    }

    state.remove();
    list.replaceChildren(...configurationNames.map((name, index) => this.createCheckbox(name, index)));
  }

  renderState(state, className, text) {
    const element = document.createElement('p');
    element.className = className;
    element.textContent = text;
    state.replaceWith(element);
  }

  /**
   * Unchecked by default, like the former server-side rendering of this destructive form.
   */
  createCheckbox(configurationName, index) {
    const wrapper = document.createElement('div');
    wrapper.className = 'form-check';

    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.id = `configurationName-${index}`;
    checkbox.className = 'form-check-input configurationNames';
    checkbox.name = 'configurationNames[]';
    checkbox.value = configurationName;

    const labelElement = document.createElement('label');
    labelElement.className = 'form-check-label';
    labelElement.htmlFor = checkbox.id;
    labelElement.textContent = configurationName;

    wrapper.append(checkbox, labelElement);
    return wrapper;
  }

  async start() {
    if (this.isRunning) {
      return;
    }

    const configurationNames = this.getCheckedValues('input.configurationNames:checked');
    const clear = this.getCheckedValues('input.clear:checked');
    if (configurationNames.length === 0 || clear.length === 0) {
      Notification.warning(label('notification.error.title'), label('clearFullIndex.selectionMissing'));
      return;
    }

    this.setRunning(true);
    try {
      const counts = await this.processRows(this.getRows(), configurationNames, clear);
      this.displayResult(counts);
    } catch (error) {
      this.displayError(error);
    } finally {
      this.setRunning(false);
    }
  }

  /**
   * Process rows sequentially. Skipped root pages get a neutral badge and the run continues.
   */
  processRows(rows, configurationNames, clear) {
    return processRootPages(rows, {
      route: 'jwtools2_clearIndex',
      // Array values must be sent as "name[]", otherwise PHP receives one comma separated string
      payload: { 'configurationNames[]': configurationNames, 'clear[]': clear },
      onStart: (row) => this.renderStatus(row, 'badge badge-info', label('clearFullIndex.status.running')),
      onDone: (row) => this.renderStatus(row, 'badge badge-success', label('clearFullIndex.status.cleared')),
      onSkipped: (row, data) => this.showStatus(row, createSkippedBadge(data)),
      onError: (row) => this.renderStatus(row, 'badge badge-danger', label('clearFullIndex.status.failed')),
    });
  }

  displayResult(counts) {
    const text = `${label('clearFullIndex.notification.success')} ${formatCounts(counts)}`;
    if (counts.failed > 0) {
      Notification.warning(label('notification.warning.title'), text);
      return;
    }
    Notification.success(label('notification.success.title'), text);
  }

  displayError(error) {
    if (error instanceof RootPageLoopError) {
      Notification.error(
        label('notification.error.title'),
        `${label('clearFullIndex.notification.error', error.rootPageUid, error.message)} ${formatCounts(error.counts)}`,
      );
      return;
    }
    Notification.error(label('notification.error.title'), getErrorMessage(error));
  }

  getRows() {
    return Array.from(document.querySelectorAll('table > tbody > tr'))
      .filter((row) => row.querySelector('.rootPageUid'));
  }

  getCheckedValues(selector) {
    return Array.from(document.querySelectorAll(selector)).map((input) => input.value);
  }

  renderStatus(row, className, text) {
    const badge = document.createElement('span');
    badge.className = className;
    badge.textContent = text;
    this.showStatus(row, badge);
  }

  showStatus(row, badge) {
    const status = row.querySelector('.status');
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
}

new ClearFullIndex();
