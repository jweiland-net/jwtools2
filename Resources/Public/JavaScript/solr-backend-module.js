import AjaxRequest from '@typo3/core/ajax/ajax-request.js';
import Modal from '@typo3/backend/modal.js';
import Notification from '@typo3/backend/notification.js';
import Severity from '@typo3/backend/severity.js';

const ROW_SELECTOR = '#solrSites tbody tr';
const ROW_BUTTON_SELECTOR = '.t3js-solr-create-index-queue';
const LABEL_PREFIX = 'mod.solr.js.';

/**
 * Module: @jweiland/jwtools2/solr-backend-module
 */
class SolrIndex {
  constructor() {
    this.showSolrProgressButton = document.getElementById('showSolrProgress');
    this.createSolrIndexQueueButton = document.getElementById('createSolrIndexQueue');
    this.isRunning = false;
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
      await this.processRows(this.getRows(), 'jwtools2_getSolrProgress', {}, (row, response) => {
        row.querySelector('.status').innerHTML = `
          <div class="progress" role="progressbar" aria-label="Solr progress" aria-valuenow="${response.progress}" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar" style="width: ${response.progress}%;"></div>
          </div>
          <small class="text-variant">${response.progress}% complete</small>`;
      });
      this.displaySuccess('Solr Status all all Sites has been updated');
    });
  }

  openIndexQueueModalForAllSites() {
    this.openIndexQueueModal(
      this.parseConfigurationNames(this.createSolrIndexQueueButton),
      this.label('indexQueueModal.description.allSites'),
      (configurationNames) => this.createIndexQueue(
        this.getRows(),
        configurationNames,
        this.label('notification.created.allSites'),
      ),
    );
  }

  openIndexQueueModalForRow(button) {
    const row = button.closest('tr');
    const rootPageUid = row.querySelector('.rootPageUid').dataset.rootPageUid;
    const siteTitle = button.dataset.siteTitle || '';
    this.openIndexQueueModal(
      this.parseConfigurationNames(button),
      this.label('indexQueueModal.description.site', siteTitle, rootPageUid),
      (configurationNames) => this.createIndexQueue(
        [row],
        configurationNames,
        this.label('notification.created.site', siteTitle),
      ),
    );
  }

  createIndexQueue(rows, configurationNames, successMessage) {
    this.runExclusive(async () => {
      const payload = { 'configurationNames[]': configurationNames };
      await this.processRows(rows, 'jwtools2_createSolrIndexQueue', payload, (row, response) => {
        this.renderIndexQueueStatus(row, response);
      });
      this.displaySuccess(successMessage);
    });
  }

  parseConfigurationNames(element) {
    try {
      const configurationNames = JSON.parse(element?.dataset.configurationNames || '[]');
      return Array.isArray(configurationNames) ? configurationNames : [];
    } catch {
      return [];
    }
  }

  openIndexQueueModal(configurationNames, description, onConfirm) {
    if (this.isRunning) {
      return;
    }

    const content = this.buildModalContent(configurationNames, description);
    const buttons = [{
      text: this.label('indexQueueModal.button.cancel'),
      btnClass: 'btn-default',
      name: 'cancel',
      trigger: (event, modal) => modal.hideModal(),
    }];

    if (configurationNames.length > 0) {
      buttons.push({
        text: this.label('indexQueueModal.button.create'),
        btnClass: 'btn-primary',
        name: 'create',
        active: true,
        trigger: (event, modal) => this.confirmModal(content, modal, onConfirm),
      });
    }

    const modal = Modal.advanced({
      title: this.label('indexQueueModal.title'),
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
      content.append(this.createElement('p', 'mb-0', this.label('indexQueueModal.noConfigurations')));
      return content;
    }

    const fieldset = document.createElement('fieldset');
    fieldset.append(this.createElement('legend', 'form-label h6', this.label('indexQueueModal.configurations')));
    configurationNames.forEach((configurationName, index) => {
      fieldset.append(this.buildCheckbox(configurationName, `jwtools2-index-queue-configuration-${index}`));
    });

    const hint = this.createElement(
      'div',
      'alert alert-warning mt-3 mb-0 t3js-no-selection-hint',
      this.label('indexQueueModal.noSelection'),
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
    const button = this.createElement('button', 'btn btn-default btn-sm mb-3', this.label('indexQueueModal.deselectAll'));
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
      button.textContent = this.label(hasSelection ? 'indexQueueModal.deselectAll' : 'indexQueueModal.selectAll');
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

    const label = this.createElement('label', 'form-check-label', configurationName);
    label.htmlFor = id;

    wrapper.append(checkbox, label);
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
      badges.push(this.createElement('span', 'badge badge-success', this.label('status.created', initialized.join(', '))));
    }
    if (failed.length > 0) {
      badges.push(this.createElement('span', 'badge badge-warning', this.label('status.failed', failed.join(', '))));
    }
    if (badges.length === 0) {
      badges.push(this.createElement('span', 'badge badge-info', this.label('status.nothingToCreate')));
    }

    row.querySelector('.status').replaceChildren(...badges);
  }

  /**
   * Prevents parallel runs: all trigger buttons are disabled until the task has finished.
   */
  async runExclusive(task) {
    if (this.isRunning) {
      return;
    }

    this.isRunning = true;
    this.setTriggerButtonsDisabled(true);
    try {
      await task();
    } catch {
      this.displayError();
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
   * Process the given rows one after another. Stops at the first failing row.
   * The given rows are not modified, so every run starts with the complete list.
   */
  async processRows(rows, route, payload, onRowSuccess) {
    for (const row of rows) {
      // Requests are sent sequentially on purpose to keep the server load low
      const response = await this.processRow(row, route, payload);
      onRowSuccess(row, response);
    }
  }

  async processRow(row, route, payload) {
    const formData = new FormData();
    formData.append('rootPageUid', row.querySelector('.rootPageUid').dataset.rootPageUid);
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

  label(key, ...values) {
    let text = window.TYPO3?.lang?.[LABEL_PREFIX + key] || key;
    values.forEach((value) => {
      text = text.replace('%s', () => String(value));
    });
    return text;
  }

  displaySuccess(label) {
    if (typeof label === 'string' && label !== '') {
      Notification.success(this.label('notification.success.title'), label);
    }
  }

  displayError() {
    Notification.error(this.label('notification.error.title'), this.label('notification.error.message'));
  }
}

const solrIndex = new SolrIndex();
