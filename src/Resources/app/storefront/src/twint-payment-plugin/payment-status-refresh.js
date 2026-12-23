import Plugin from 'src/plugin-system/plugin.class';
import HttpClient from "src/service/http-client.service";
import DomAccess from 'src/helper/dom-access.helper';
import ExpressCheckoutButton from './express-checkout-button';
import AjaxOffCanvas from 'src/plugin/offcanvas/ajax-offcanvas.plugin';
import Iterator from 'src/helper/iterator.helper';

export default class PaymentStatusRefresh extends Plugin {
  static POLL_LIMIT = 500;
  
  static startedAt = null;

  // The instance whose payment the shared Express modal shows; null once that modal is closed.
  static active = null;

  static options = {
    containerSelector: '.twint-qr-container',
    pairingHash: null,
    interval: 1000,
    expressCheckout: false
  };

  count = 0;

  init() {
    this.checking = false;
    this.client = new HttpClient();

    if (this.options.expressCheckout) {
      this.checkExpressCheckoutStatus();
    } else {
      this.$container = DomAccess.querySelector(document, this.options.containerSelector);
      this.pairingId = this.$container.getAttribute('data-pairing-id');

      this.checkRegularCheckoutStatus();
    }

    this.modal = null;
    this.success = false;

    this.timeoutId = null;
  }

  begin(){
    PaymentStatusRefresh.startedAt = new Date();
  }

  getDomain() {
    this.domain = "";
    if (window.hasOwnProperty('storefrontUrl')) {
      this.domain = window.storefrontUrl;
    }

    return this.domain;
  }

  reachLimit() {
    if (this.checking || this.count > PaymentStatusRefresh.POLL_LIMIT) {
      return true;
    }

    this.count++;
    this.checking = true;

    return false;
  }

  registerEvents() {
    if (!this.registered) {
      ExpressCheckoutButton.modal.setOnClosed(this.onModalClosed.bind(this));
      PaymentStatusRefresh.active = this;

      this.registered = true;
    }
  }

  onModalClosed(event) {
    if (PaymentStatusRefresh.active === this) {
      PaymentStatusRefresh.active = null;
    }

    clearTimeout(this.timeoutId);
    PaymentStatusRefresh.startedAt = null;

    this.cancelPayment();
    
    if (this.isOnCartPage() && this.success) {
      window.location.reload();
    }
  }

  cancelPayment() {
    let url = window.router['frontend.twint.cancel'];
    url = url.replace('--hash--', this.options.pairingHash);

    this.client.post(url, [], (response, request) => {
      // 404: the pairing is not (or no longer) this shopper's; nothing to cancel.
      if (request.status === 404) {
        return;
      }

      const data = JSON.parse(response);

      // An already-finished pairing answers {success:false, finished:true}: a benign
      // no-op (e.g. the modal closed after payment), not an error.
      if (data.finished) {
        return;
      }

      if (request.status !== 200 || !data.success) {
        console.error("Cannot cancel payment");
      }
    });
  }

  checkExpressCheckoutStatus() {
    if(!PaymentStatusRefresh.startedAt){
      this.begin();
    }

    this.registerEvents();

    if (this.reachLimit())
      return;

    let url = window.router['frontend.twint.monitoring'];
    url = url.replace('--hash--', this.options.pairingHash);

    this.client.get(url, (response, request) => {
      this.checking = false;

      // A poll that was in flight when the modal closed is answered later. The modal and the
      // timer may belong to a newer payment by then, so this answer must not touch them.
      if (PaymentStatusRefresh.active !== this) {
        return;
      }

      if (request.status === 404) {
        return this.onPairingGone();
      }

      if (request.status !== 200) {
        return this.onError(request);
      }

      const data = JSON.parse(response);

      if (data.completed) {
        PaymentStatusRefresh.startedAt = null;

        if (data.orderId) {
          return this.onExpressPaid(data);
        }

        if(data.status === 'FAILED'){
          return this.onFailed(data);
        }

        ExpressCheckoutButton.modal.close();
        this.onModalClosed();
      } else {
        let interval = this.getInterval();
        if(interval > 0) {
          this.timeoutId = setTimeout(this.checkExpressCheckoutStatus.bind(this), interval);
        }
      }
    });
  }

  onFailed(data){
    ExpressCheckoutButton.modal.updateContent(data['error-message']);
    let titleEl = DomAccess.querySelector(document, '.js-pseudo-modal .twint-modal .modal-title');
    titleEl.innerHTML = titleEl.getAttribute('data-finish');
  }

  // The server answers 404 for a pairing that does not exist or is not this shopper's
  // (e.g. the session changed while the modal was open). Final: stop polling, close the modal.
  onPairingGone() {
    clearTimeout(this.timeoutId);
    PaymentStatusRefresh.startedAt = null;
    this.success = false;

    ExpressCheckoutButton.modal.close();
  }

  isOnCartPage() {
    let cartRoute = window.router['frontend.checkout.cart.page'];

    return window.location.pathname.includes(cartRoute);
  }

  onExpressPaid(response) {
    this.success = true;

    const CartWidgetPluginInstances = window.PluginManager.getPluginInstances('CartWidget');
    Iterator.iterate(CartWidgetPluginInstances, instance => instance.fetch());
    this.$emitter.publish('fetchCartWidgets');
    AjaxOffCanvas.close();

    if(response.orderId && response['thank-you']){
      this.ThankYouPageLoaded(response['thank-you']);

      return;
    }

    this.loadThankYouPage(response['thank-you']);
  }

  loadThankYouPage() {
    let url = window.router['frontend.twint.express'];
    url = url.replace('--hash--', this.options.pairingHash);
    this.client.get(url, this.ThankYouPageLoaded.bind(this));
  }

  ThankYouPageLoaded(response) {
    ExpressCheckoutButton.modal.updateContent(response);
    let titleEl = DomAccess.querySelector(document, '.js-pseudo-modal .twint-modal .modal-title');
    titleEl.innerHTML = titleEl.getAttribute('data-finish');
  }

  checkRegularCheckoutStatus() {
    if (this.reachLimit())
      return;

    let url = window.router['frontend.twint.monitoring'];
    url = url.replace('--hash--', this.pairingId);

    this.client.get(url, (response) => {
      this.checking = false;
      try {
        const jsonResponse = JSON.parse(response);
        const completed = (typeof jsonResponse.completed === "boolean") ? jsonResponse.completed : false;
        if (completed) {
          PaymentStatusRefresh.startedAt = null;
          location.reload();
        } else {
          let interval = this.getInterval();
          if(interval > 0) {
            this.timeoutId = setTimeout(this.checkRegularCheckoutStatus.bind(this), interval);
          }
        }
      } catch (e) {
      }
    }, 'application/json', true);
  }

  onError(request) {
    ExpressCheckoutButton.modal.updateContent(request.responseText);
    let titleEl = DomAccess.querySelector(document, '.js-pseudo-modal .twint-modal .modal-title');
    titleEl.innerHTML = titleEl.getAttribute('data-finish');

    this.success = false;
    PaymentStatusRefresh.startedAt = null;
  }

  getInterval(){
    if(!PaymentStatusRefresh.startedAt){
      this.begin();
    }

    let now = new Date();
    const seconds = Math.floor((now - PaymentStatusRefresh.startedAt) / 1000);

    let currentInterval = 2000; // Default to the first interval

    // express
    let stages = {
      0: 2000,
      600: 10000, //10 mins
      3600: 0 // 1 hour
    }

    //regular
    if(!this.options.expressCheckout){
      stages ={
        0: 2000,
        300: 10000, //5 min
        3600: 0 // 1 hour
      }
    }

    for (const [second, interval] of Object.entries(stages)) {
      if (seconds >= parseInt(second)) {
        currentInterval = interval;
      } else {
        break;
      }
    }

    return currentInterval;
  }
}
