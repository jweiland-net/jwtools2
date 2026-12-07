/**
 * Module: @jweiland/jwtools2/clear-index-form
 *
 * Clearing the index needs at least one index queue configuration AND at least one target.
 * This module shows a live summary of the selection and keeps the submit button disabled
 * until both groups have a selection. The server-side validation stays as fallback.
 *
 * Used by the "Clear index" form of one site and by the "Clear full index" form.
 * Markup contract:
 *   - form[data-clear-index-form]
 *   - [data-clear-index-group="configurations|targets"] fieldsets with the checkboxes
 *   - [data-clear-index-role="summary"] and [data-clear-index-role="submit"]
 * Checkboxes may be added later (e.g. the configurations of the "Clear full index"
 * form are loaded via AJAX). The module that adds them keeps the form busy meanwhile
 * and dispatches BUSY_EVENT afterwards, which re-evaluates the selection.
 *
 * Another module may process the form asynchronously (see clear-full-index.js).
 * While it runs, it sets the attribute BUSY_ATTRIBUTE on the form and dispatches
 * BUSY_EVENT on every change of that state. As long as the form is busy, this
 * module keeps the submit button disabled and locks the selection.
 */
export const BUSY_ATTRIBUTE = 'data-clear-index-busy';
export const BUSY_EVENT = 'jwtools2:clear-index:busy-change';

class ClearIndexForm {
  constructor(form) {
    this.form = form;
    this.summary = form.querySelector('[data-clear-index-role="summary"]');
    this.submitButton = form.querySelector('[data-clear-index-role="submit"]');
    this.form.addEventListener('change', () => this.update());
    this.form.addEventListener(BUSY_EVENT, () => this.update());
    this.summary.hidden = false;
    this.update();
  }

  isBusy() {
    return this.form.getAttribute(BUSY_ATTRIBUTE) === 'true';
  }

  getCheckedBoxes(group) {
    return Array.from(this.form.querySelectorAll(
      `[data-clear-index-group="${group}"] input[type="checkbox"]:checked`,
    ));
  }

  update() {
    const configurations = this.getCheckedBoxes('configurations');
    const targets = this.getCheckedBoxes('targets');
    const isReady = configurations.length > 0 && targets.length > 0;
    const isBusy = this.isBusy();

    this.submitButton.disabled = !isReady || isBusy;
    this.lockGroups(isBusy);
    this.showState(isReady ? 'ready' : 'incomplete');
    if (isReady) {
      this.renderSelection(configurations, targets);
      return;
    }

    this.showHint(this.getHintName(configurations.length > 0, targets.length > 0));
  }

  /**
   * Keep the selection stable while the form is processed,
   * so the summary always matches what is being cleared.
   */
  lockGroups(isLocked) {
    this.form.querySelectorAll('fieldset[data-clear-index-group]').forEach((fieldset) => {
      fieldset.disabled = isLocked;
    });
  }

  getHintName(hasConfigurations, hasTargets) {
    if (hasConfigurations) {
      return 'missingTargets';
    }

    return hasTargets ? 'missingConfigurations' : 'empty';
  }

  showState(stateName) {
    this.summary.querySelectorAll('[data-clear-index-state]').forEach((element) => {
      element.hidden = element.dataset.clearIndexState !== stateName;
    });
  }

  showHint(hintName) {
    this.summary.querySelectorAll('[data-clear-index-hint]').forEach((element) => {
      element.hidden = element.dataset.clearIndexHint !== hintName;
    });
  }

  renderSelection(configurations, targets) {
    const targetList = this.summary.querySelector('[data-clear-index-summary="targets"]');
    targetList.replaceChildren(...targets.map((checkbox) => this.createElement('li', '', this.getLabelText(checkbox))));

    const configurationList = this.summary.querySelector('[data-clear-index-summary="configurations"]');
    configurationList.replaceChildren(
      ...configurations.map((checkbox) => this.createElement('span', 'badge badge-default', checkbox.value)),
    );
  }

  getLabelText(checkbox) {
    const label = this.form.querySelector(`label[for="${CSS.escape(checkbox.id)}"]`);
    return label ? label.textContent.trim() : checkbox.value;
  }

  createElement(tagName, className, text) {
    const element = document.createElement(tagName);
    if (className !== '') {
      element.className = className;
    }
    element.textContent = text;
    return element;
  }
}

document.querySelectorAll('form[data-clear-index-form]').forEach((form) => {
  if (form.querySelector('[data-clear-index-role="summary"]') && form.querySelector('[data-clear-index-role="submit"]')) {
    new ClearIndexForm(form);
  }
});
