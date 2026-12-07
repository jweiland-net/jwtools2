import Modal from '@typo3/backend/modal.js';
import Notification from '@typo3/backend/notification.js';
import Severity from '@typo3/backend/severity.js';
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

const ROW_SELECTOR = '#solrSites tbody tr';
const ROW_BUTTON_SELECTOR = '.t3js-solr-create-index-queue';

/**
 * Module: @jweiland/jwtools2/solr-backend-module
 */
class SolrIndex {
  constructor() {
    this.showSolrProgressButton = document.getElementById('showSolrProgress');
    this.createSolrIndexQueueButton = document.getElementById('createSolrIndexQueue');
    this.isRunning = false;
    // Union of the configuration names of all root pages, loaded once per page view
    this.configurationNamesOfAllSites = null;
    this.init();
  }

  init() {
    this.showSolrProgressButton?.addEventListener('click', (event) => {
      event.preventDefault();
      this.showSolrProgress();
    });

    this.createSolrIndexQueueButton?.addEventListener('click', (event) => {
      event.preventDefault();
      this.openIndexQueueModalForAllSites();
    });

    document.querySelectorAll(ROW_BUTTON_SELECTOR).forEach((button) => {
      button.addEventListener('click', (event) => {
        event.preventDefault();
        this.openIndexQueueModalForRow(button);
      });
    });
  }

  /**
   * Always collect a fresh list of rows, so subsequent runs process all rows again.
   */
  getRows() {
    return Array.from(document.querySelectorAll(ROW_SELECTOR));
  }

  getTriggerButtons() {
    return [
      this.showSolrProgressButton,
      this.createSolrIndexQueueButton,
      ...document.querySelectorAll(ROW_BUTTON_SELECTOR),
    ].filter((button) => button instanceof HTMLButtonElement);
  }

  showSolrProgress() {
    this.runExclusive(async () => {
      const counts = await this.processRows(this.getRows(), 'jwtools2_getSolrProgress', {}, (row, response) => {
        row.querySelector('.status').innerHTML = `
          <div class="progress" role="progressbar" aria-label="Solr progress" aria-valuenow="${response.progress}" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar" style="width: ${response.progress}%;"></div>
          </div>
          <small class="text-variant">${response.progress}% complete</small>`;
      });
      this.displaySuccess(label('notification.progress.updated'), counts);
    });
  }

  async openIndexQueueModalForAllSites() {
    const configurationNames = await this.getConfigurationNamesOfAllSites();
    if (configurationNames === null) {
      return;
    }

    this.openIndexQueueModal(
      configurationNames,
      label('indexQueueModal.description.allSites'),
      (selectedConfigurationNames) => this.createIndexQueue(
        this.getRows(),
        selectedConfigurationNames,
        label('notification.created.allSites'),
      ),
    );
  }

  /**
   * The union needs TypoScript of every site, so it is loaded in batches on first use only.
   * Returns null if loading failed or another task is running.
   */
  async getConfigurationNamesOfAllSites() {
    if (this.configurationNamesOfAllSites === null) {
      const button = this.createSolrIndexQueueButton;
      const result = await this.runExclusive(() => this.withButtonProgress(
        button,
        (onProgress) => loadConfigurationNames(this.getRows().map(getRootPageUid), onProgress),
      ));
      this.configurationNamesOfAllSites = result ? result.configurationNames : null;
    }

    return this.configurationNamesOfAllSites;
  }

  async openIndexQueueModalForRow(button) {
    const row = button.closest('tr');
    const rootPageUid = getRootPageUid(row);
    const siteTitle = button.dataset.siteTitle || '';
    const result = await this.runExclusive(() => loadConfigurationNames([rootPageUid]));
    if (!result) {
      return;
    }

    const site = result.sites[0];
    if (site?.skipped === true) {
      row.querySelector('.status').replaceChildren(createSkippedBadge(site));
      Notification.info(label('notification.skipped.title'), label('notification.skipped.site', siteTitle, site.message));
      return;
    }

    this.openIndexQueueModal(
      result.configurationNames,
      label('indexQueueModal.description.site', siteTitle, rootPageUid),
      (configurationNames) => this.createIndexQueue(
        [row],
        configurationNames,
        label('notification.created.site', siteTitle),
      ),
    );
  }

  createIndexQueue(rows, configurationNames, successMessage) {
    this.runExclusive(async () => {
      const payload = { 'configurationNames[]': configurationNames };
      const counts = await this.processRows(rows, 'jwtools2_createSolrIndexQueue', payload, (row, response) => {
        this.renderIndexQueueStatus(row, response);
      });
      this.displaySuccess(successMessage, counts);
    });
  }

  /**
   * Shows the loading progress ("x/y") inside the button while the task runs.
   */
  async withButtonProgress(button, task) {
    const originalContent = Array.from(button?.childNodes || []);
    const onProgress = (processed, total) => {
      button?.replaceChildren(label('configurationNames.loading', processed, total));
    };
    try {
      onProgress(0, this.getRows().length);
      return await task(onProgress);
    } finally {
      button?.replaceChildren(...originalContent);
    }
  }

  openIndexQueueModal(configurationNames, description, onConfirm) {
    if (this.isRunning) {
      return;
    }

    const content = this.buildModalContent(configurationNames, description);
    const buttons = [{
      text: label('indexQueueModal.button.cancel'),
      btnClass: 'btn-default',
      name: 'cancel',
      trigger: (event, modal) => modal.hideModal(),
    }];

    if (configurationNames.length > 0) {
      buttons.push({
        text: label('indexQueueModal.button.create'),
        btnClass: 'btn-primary',
        name: 'create',
        active: true,
        trigger: (event, modal) => this.confirmModal(content, modal, onConfirm),
      });
    }

    const modal = Modal.advanced({
      title: label('indexQueueModal.title'),
      content,
      severity: Severity.notice,
      buttons,
    });
    content.addEventListener('change', () => this.updateModalState(content, modal));
  }

  confirmModal(content, modal, onConfirm) {
    const configurationNames = this.getSelectedConfigurationNames(content);
    if (configurationNames.length === 0) {
      this.updateModalState(content, modal);
      return;
    }

    modal.hideModal();
    onConfirm(configurationNames);
  }

  getSelectedConfigurationNames(content) {
    return Array.from(content.querySelectorAll('input[type="checkbox"]:checked'))
      .map((checkbox) => checkbox.value);
  }

  updateModalState(content, modal) {
    const hasSelection = this.getSelectedConfigurationNames(content).length > 0;
    content.querySelector('.t3js-no-selection-hint').hidden = hasSelection;
    const createButton = modal.querySelector('button[name="create"]');
    if (createButton) {
      createButton.disabled = !hasSelection;
    }
  }

  buildModalContent(configurationNames, description) {
    const content = document.createElement('div');
    if (configurationNames.length === 0) {
      content.append(this.createElement('p', 'mb-0', label('indexQueueModal.noConfigurations')));
      return content;
    }

    const fieldset = document.createElement('fieldset');
    fieldset.append(this.createElement('legend', 'form-label h6', label('indexQueueModal.configurations')));
    configurationNames.forEach((configurationName, index) => {
      fieldset.append(this.buildCheckbox(configurationName, `jwtools2-index-queue-configuration-${index}`));
    });

    const hint = this.createElement(
      'div',
      'alert alert-warning mt-3 mb-0 t3js-no-selection-hint',
      label('indexQueueModal.noSelection'),
    );
    hint.setAttribute('role', 'alert');
    hint.hidden = true;

    content.append(this.createElement('p', '', description), this.buildToggleButton(content), fieldset, hint);
    return content;
  }

  /**
   * Allows to deselect all configurations at once, e.g. to run only a single one.
   */
  buildToggleButton(content) {
    const button = this.createElement('button', 'btn btn-default btn-sm mb-3', label('indexQueueModal.deselectAll'));
    button.type = 'button';
    button.addEventListener('click', () => {
      const checkboxes = Array.from(content.querySelectorAll('input[type="checkbox"]'));
      const checkAll = checkboxes.every((checkbox) => !checkbox.checked);
      checkboxes.forEach((checkbox) => {
        checkbox.checked = checkAll;
      });
      content.dispatchEvent(new Event('change'));
    });
    content.addEventListener('change', () => {
      const hasSelection = this.getSelectedConfigurationNames(content).length > 0;
      button.textContent = label(hasSelection ? 'indexQueueModal.deselectAll' : 'indexQueueModal.selectAll');
    });
    return button;
  }

  buildCheckbox(configurationName, id) {
    const wrapper = this.createElement('div', 'form-check');
    const checkbox = this.createElement('input', 'form-check-input');
    checkbox.type = 'checkbox';
    checkbox.id = id;
    checkbox.name = 'configurationNames[]';
    checkbox.value = configurationName;
    checkbox.checked = true;

    const labelElement = this.createElement('label', 'form-check-label', configurationName);
    labelElement.htmlFor = id;

    wrapper.append(checkbox, labelElement);
    return wrapper;
  }

  createElement(tagName, className = '', text = '') {
    const element = document.createElement(tagName);
    if (className !== '') {
      element.className = className;
    }
    if (text !== '') {
      element.textContent = text;
    }
    return element;
  }

  renderIndexQueueStatus(row, response) {
    const initialized = Array.isArray(response.initialized) ? response.initialized : [];
    const failed = Array.isArray(response.failed) ? response.failed : [];
    const badges = [];

    if (initialized.length > 0) {
      badges.push(this.createElement('span', 'badge badge-success', label('status.created', initialized.join(', '))));
    }
    if (failed.length > 0) {
      badges.push(this.createElement('span', 'badge badge-warning', label('status.failed', failed.join(', '))));
    }
    if (badges.length === 0) {
      badges.push(this.createElement('span', 'badge badge-info', label('status.nothingToCreate')));
    }

    row.querySelector('.status').replaceChildren(...badges);
  }

  /**
   * Prevents parallel runs: all trigger buttons are disabled until the task has finished.
   * Returns the result of the task, or undefined if it failed or another task is running.
   */
  async runExclusive(task) {
    if (this.isRunning) {
      return undefined;
    }

    this.isRunning = true;
    this.setTriggerButtonsDisabled(true);
    try {
      return await task();
    } catch (error) {
      this.displayError(error);
      return undefined;
    } finally {
      this.isRunning = false;
      this.setTriggerButtonsDisabled(false);
    }
  }

  setTriggerButtonsDisabled(disabled) {
    this.getTriggerButtons().forEach((button) => {
      button.disabled = disabled;
    });
  }

  /**
   * Process the given rows one after another. Skipped root pages get a neutral badge and
   * the loop continues. A real error stops the loop (see STOP_ON_ERROR in solr-root-pages.js).
   * The given rows are not modified, so every run starts with the complete list.
   */
  processRows(rows, route, payload, onRowSuccess) {
    return processRootPages(rows, {
      route,
      payload,
      onDone: onRowSuccess,
      onSkipped: (row, response) => row.querySelector('.status').replaceChildren(createSkippedBadge(response)),
      onError: (row) => row.querySelector('.status').replaceChildren(
        this.createElement('span', 'badge badge-danger', label('status.error')),
      ),
    });
  }

  /**
   * Success message plus counts, e.g. "340 done, 5 skipped.".
   * With STOP_ON_ERROR disabled, failed root pages turn it into a warning.
   */
  displaySuccess(message, counts) {
    const text = counts ? `${message} ${formatCounts(counts)}` : message;
    if (counts?.failed > 0) {
      Notification.warning(label('notification.warning.title'), text);
      return;
    }
    Notification.success(label('notification.success.title'), text);
  }

  displayError(error) {
    if (error instanceof RootPageLoopError) {
      Notification.error(
        label('notification.error.title'),
        `${label('notification.error.rootPage', error.rootPageUid, error.message)} ${formatCounts(error.counts)}`,
      );
      return;
    }
    const message = error ? `${label('notification.error.message')} (${getErrorMessage(error)})` : label('notification.error.message');
    Notification.error(label('notification.error.title'), message);
  }
}

const solrIndex = new SolrIndex();
