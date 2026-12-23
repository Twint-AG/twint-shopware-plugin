import PseudoModalUtil from 'src/utility/modal-extension/pseudo-modal.util';

export default class TwintModal extends PseudoModalUtil {
  _open(cb) {
    super._open(cb);

    let self = this;
    this._modal.addEventListener('hidden.bs.modal', function (event) {
      self.onClosed(event);
    });
    this._modal.addEventListener('shown.bs.modal', function () {
      self._shown = true;
      if (self._closeRequested) {
        self.close();
      }
    });
  }
  _create(){
    super._useBackdrop = 'static';
    this._shown = false;
    this._closeRequested = false;
    super._create();
  }

  // Shopware shows the modal after a delay and Bootstrap ignores a hide until the modal is
  // fully shown, so a close asked for before that is carried out once it is shown.
  close() {
    if (!this._shown) {
      this._closeRequested = true;
      return;
    }

    super.close();
  }

  setOnClosed(cb){
    this.onClosed = cb;
  }
}
