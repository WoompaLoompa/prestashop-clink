/**
 * PrestaShop CLINK Checkout
 *
 * Client-side CLINK payment UI for PrestaShop.
 * Handles noffer decoding, invoice generation, QR display, and payment polling.
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

import {
  ClinkSDK,
  generateSecretKey,
  decodeBech32,
} from '@shocknet/clink-sdk';
import qrcode from 'qrcode-generator';

function el(tag, attrs = {}, children = []) {
  const elem = document.createElement(tag);
  for (const [key, val] of Object.entries(attrs)) {
    if (key === 'className') elem.className = val;
    else if (key === 'textContent') elem.textContent = val;
    else if (key === 'innerHTML') elem.innerHTML = val;
    else if (key.startsWith('on')) elem.addEventListener(key.slice(2).toLowerCase(), val);
    else elem.setAttribute(key, val);
  }
  for (const child of children) {
    if (typeof child === 'string') elem.appendChild(document.createTextNode(child));
    else if (child) elem.appendChild(child);
  }
  return elem;
}

function formatAmount(sats, format) {
  switch (format) {
    case 'btc':
      return (sats / 100000000).toFixed(8) + ' BTC';
    case 'bip0177':
      return '\u20BF ' + (sats / 100000000).toFixed(8);
    case 'sats':
    default:
      return Number(sats).toLocaleString() + ' sats';
  }
}

const I18N = {
  generatingInvoice: 'Generating Lightning Invoice...',
  scanToPay: 'Scan with your Lightning Wallet to pay',
  copyInvoice: 'Copy Invoice',
  invoiceCopied: 'Copied!',
  waitingPayment: 'Waiting for payment confirmation...',
  paymentConfirmed: 'Payment confirmed!',
  paymentError: 'Error generating invoice. Please try again.',
  expired: 'Invoice expired. Please try again.',
  openInWallet: 'Open in Wallet',
  tryAgain: 'Try Again',
  ndebitTitle: 'Setup Auto-Renewal',
  ndebitDescription: 'This product supports auto-renewal. Enter your CLINK Debit string to enable automatic payments for future renewals.',
  ndebitPlaceholder: 'ndebit1...',
  ndebitSave: 'Save & Enable Auto-Renewal',
  ndebitSkip: 'Not now',
  ndebitSaved: 'Auto-renewal enabled! Future payments will be processed automatically.',
  ndebitInvalid: 'Please enter a valid ndebit string starting with "ndebit1".',
};

class ClinkPaymentUI {
  constructor(container, data) {
    this.container = container;
    this.data = data;
    this.sdk = null;
    this.invoice = null;
    this.paid = false;
    this.pollTimer = null;
    this.startTime = Date.now();
    this.timeout = parseInt(data.timeout, 10) * 1000 || 600000;
    this.currencyFormat = data.currencyDisplay || 'sats';
    this.hasSubscription = data.hasSubscription === '1';
    this.ndebitUrl = data.ndebitUrl || '';
    this.render();
  }

  render() {
    this.container.innerHTML = '';
    this.container.appendChild(
      el('div', { className: 'clink-container' }, [
        el('div', { className: 'clink-header' }, [
          el('div', { className: 'clink-bolt-icon' }, ['\u26A1']),
          el('h3', { textContent: I18N.generatingInvoice }),
        ]),
        el('div', { className: 'clink-loader' }, [
          el('div', { className: 'clink-spinner' }),
        ]),
      ])
    );
    this.generateInvoice();
  }

  async generateInvoice() {
    try {
      const nofferData = this.data.noffer;
      if (!nofferData || !nofferData.startsWith('noffer1')) {
        throw new Error('Invalid noffer string');
      }

      const decoded = decodeBech32(nofferData);
      if (!decoded || decoded.type !== 'noffer') {
        throw new Error('Invalid noffer type');
      }

      const offer = decoded.data;

      const ephemeralKey = generateSecretKey();
      this.sdk = new ClinkSDK({
        privateKey: ephemeralKey,
        relays: [offer.relay],
        toPubKey: offer.pubkey,
        defaultTimeoutSeconds: parseInt(this.data.timeout, 10) || 600,
      });

      const amountSats = parseInt(this.data.amountSats, 10);
      if (!amountSats || amountSats <= 0) {
        throw new Error('Invalid amount');
      }

      const description = (this.data.description || '').substring(0, 100);

      const receiptCallback = () => {
        this.onPaymentConfirmed();
      };

      const response = await this.sdk.Noffer(
        {
          offer: offer.offer,
          amount_sats: amountSats,
          description: description,
          expires_in_seconds: parseInt(this.data.timeout, 10) || 600,
        },
        receiptCallback
      );

      if ('bolt11' in response && response.bolt11) {
        this.invoice = response.bolt11;
        this.showInvoice();
      } else if ('error' in response) {
        let errMsg = response.error || 'Unknown error';
        if (response.range) {
          errMsg += ' (allowed range: ' + response.range.min + ' - ' + response.range.max + ' sats)';
        }
        throw new Error(errMsg);
      } else {
        throw new Error('Unexpected response from CLINK provider');
      }
    } catch (err) {
      console.error('CLINK invoice generation failed:', err);
      this.showError(err.message || I18N.paymentError);
    }
  }

  showInvoice() {
    const bolt11 = this.invoice;
    const qr = qrcode(0, 'M');
    qr.addData(bolt11.toUpperCase());
    qr.make();
    const qrDataUrl = qr.createDataURL(10, 4);
    const walletUrl = 'lightning:' + bolt11.toUpperCase();
    const formattedAmount = formatAmount(this.data.amountSats, this.currencyFormat);

    this.container.innerHTML = '';
    this.container.appendChild(
      el('div', { className: 'clink-container' }, [
        el('div', { className: 'clink-header' }, [
          el('div', { className: 'clink-bolt-icon' }, ['\u26A1']),
          el('h3', { textContent: I18N.scanToPay }),
        ]),
        el('div', { className: 'clink-qr' }, [
          el('img', {
            src: qrDataUrl,
            alt: 'Lightning Invoice QR Code',
            className: 'clink-qr-img',
          }),
        ]),
        el('div', { className: 'clink-amount' }, [
          el('span', { textContent: formattedAmount }),
        ]),
        el('div', { className: 'clink-actions' }, [
          el('a', {
            href: walletUrl,
            className: 'clink-btn clink-btn-primary',
            textContent: I18N.openInWallet,
          }),
          el('button', {
            className: 'clink-btn clink-btn-secondary',
            textContent: I18N.copyInvoice,
            onClick: () => this.copyInvoice(bolt11),
          }),
        ]),
        el('div', { className: 'clink-status' }, [
          el('div', { className: 'clink-status-waiting' }, [
            el('div', { className: 'clink-spinner clink-spinner-sm' }),
            el('span', { textContent: I18N.waitingPayment }),
          ]),
        ]),
      ])
    );

    this.startPolling();
  }

  async copyInvoice(bolt11) {
    try {
      await navigator.clipboard.writeText(bolt11.toUpperCase());
    } catch {
      const textarea = document.createElement('textarea');
      textarea.value = bolt11.toUpperCase();
      document.body.appendChild(textarea);
      textarea.select();
      document.execCommand('copy');
      document.body.removeChild(textarea);
    }

    const btn = this.container.querySelector('.clink-btn-secondary');
    if (btn) {
      const original = btn.textContent;
      btn.textContent = I18N.invoiceCopied;
      setTimeout(() => { btn.textContent = original; }, 2000);
    }
  }

  startPolling() {
    if (this.pollTimer) clearInterval(this.pollTimer);

    this.pollTimer = setInterval(async () => {
      if (this.paid) return;

      if (Date.now() - this.startTime > this.timeout) {
        this.showExpired();
        return;
      }

      try {
        const resp = await fetch(this.data.validationUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: new URLSearchParams({
            order_id: this.data.orderId,
          }),
        });
        const json = await resp.json();
        if (json.paid) {
          this.onPaymentConfirmed();
        }
      } catch (err) {
        console.error('Poll error:', err);
      }
    }, parseInt(this.data.pollInterval, 10) || 5000);
  }

  async markPaid() {
    try {
      const resp = await fetch(this.data.ajaxUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
          order_id: this.data.orderId,
        }),
      });
      return await resp.json();
    } catch {
      return { success: false };
    }
  }

  onPaymentConfirmed() {
    if (this.paid) return;
    this.paid = true;

    if (this.pollTimer) {
      clearInterval(this.pollTimer);
      this.pollTimer = null;
    }

    if (this.hasSubscription && this.ndebitUrl) {
      this.markPaid().then(() => this.showNdebitSetup());
    } else {
      this.markPaid().then((json) => {
        if (json.success && json.redirect) {
          window.location.href = json.redirect;
        } else {
          window.location.reload();
        }
      });
    }
  }

  showNdebitSetup() {
    this.container.innerHTML = '';
    this.container.appendChild(
      el('div', { className: 'clink-container' }, [
        el('div', { className: 'clink-header' }, [
          el('div', { className: 'clink-bolt-icon', style: 'color: #27ae60' }, ['\u2713']),
          el('h3', { textContent: I18N.paymentConfirmed }),
        ]),
        el('div', { className: 'clink-ndebit-section' }, [
          el('h4', { textContent: I18N.ndebitTitle }),
          el('p', { className: 'clink-ndebit-desc', textContent: I18N.ndebitDescription }),
          el('input', {
            type: 'text',
            className: 'clink-ndebit-input',
            placeholder: I18N.ndebitPlaceholder,
            id: 'clink-ndebit-input',
          }),
          el('div', { className: 'clink-ndebit-actions' }, [
            el('button', {
              className: 'clink-btn clink-btn-primary',
              textContent: I18N.ndebitSave,
              onClick: () => this.saveNdebit(),
            }),
            el('button', {
              className: 'clink-btn clink-btn-secondary',
              textContent: I18N.ndebitSkip,
              onClick: () => this.redirectAfterPayment(),
            }),
          ]),
          el('div', { className: 'clink-ndebit-saved', id: 'clink-ndebit-saved', style: 'display:none' }, [
            el('span', { className: 'clink-ndebit-saved-icon' }, ['\u2713']),
            el('span', { textContent: I18N.ndebitSaved }),
          ]),
        ]),
      ])
    );
  }

  async saveNdebit() {
    const ndebitInput = document.getElementById('clink-ndebit-input');
    const ndebit = ndebitInput ? ndebitInput.value.trim() : '';

    if (!ndebit || !ndebit.startsWith('ndebit1')) {
      alert(I18N.ndebitInvalid);
      return;
    }

    try {
      const resp = await fetch(this.ndebitUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
          action_type: 'save',
          order_id: this.data.orderId,
          ndebit: ndebit,
        }),
      });
      const json = await resp.json();
      if (json.success) {
        document.getElementById('clink-ndebit-saved').style.display = 'flex';
        const input = document.querySelector('.clink-ndebit-input');
        const actions = document.querySelector('.clink-ndebit-actions');
        if (input) input.style.display = 'none';
        if (actions) actions.style.display = 'none';
        setTimeout(() => this.redirectAfterPayment(), 2000);
      } else {
        alert(json.error || 'Failed to save auto-renewal settings.');
      }
    } catch (err) {
      console.error('Ndebit save error:', err);
      alert('Error saving auto-renewal settings. Please try again.');
    }
  }

  redirectAfterPayment() {
    window.location.href = this.data.successUrl;
  }

  showError(message) {
    this.container.innerHTML = '';
    this.container.appendChild(
      el('div', { className: 'clink-container clink-error-container' }, [
        el('div', { className: 'clink-error-icon' }, ['\u2715']),
        el('p', { className: 'clink-error-msg', textContent: message }),
        el('button', {
          className: 'clink-btn clink-btn-primary',
          textContent: I18N.tryAgain,
          onClick: () => this.render(),
        }),
      ])
    );
  }

  showExpired() {
    this.container.innerHTML = '';
    this.container.appendChild(
      el('div', { className: 'clink-container clink-error-container' }, [
        el('div', { className: 'clink-error-icon' }, ['\u23F0']),
        el('p', { className: 'clink-error-msg', textContent: I18N.expired }),
        el('button', {
          className: 'clink-btn clink-btn-primary',
          textContent: I18N.tryAgain,
          onClick: () => {
            this.startTime = Date.now();
            this.render();
          },
        }),
      ])
    );
  }
}

document.addEventListener('DOMContentLoaded', () => {
  const root = document.getElementById('clink-payment-root');
  if (!root) return;

  const data = {
    orderId: root.dataset.orderId,
    amountSats: root.dataset.amountSats,
    noffer: root.dataset.noffer,
    description: root.dataset.description,
    timeout: root.dataset.timeout,
    pollInterval: root.dataset.pollInterval,
    currencyDisplay: root.dataset.currencyDisplay,
    ajaxUrl: root.dataset.ajaxUrl,
    validationUrl: root.dataset.validationUrl,
    successUrl: root.dataset.successUrl,
    hasSubscription: root.dataset.hasSubscription,
    ndebitUrl: root.dataset.ndebitUrl,
  };

  if (!data.noffer || !data.amountSats) {
    root.innerHTML = '<div class="clink-error-container"><p>Payment configuration missing.</p></div>';
    return;
  }

  new ClinkPaymentUI(root, data);
});
