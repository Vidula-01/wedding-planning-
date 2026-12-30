/* ==========================================================
   WEDORA - Admin Login page logic
   Submits dedicated admin credentials to php/admin_login.php
   ========================================================== */
(() => {
  'use strict';

  const ENDPOINT       = 'php/admin_login.php';
  const REDIRECT_URL   = 'admin.html';
  const REDIRECT_DELAY = 900;

  const form      = document.getElementById('adminLoginForm');
  const alertBox  = document.getElementById('formAlert');
  const submitBtn = document.getElementById('loginBtn');
  const btnLabel  = submitBtn.querySelector('.btn-label');

  const rules = {
    email(value) {
      const v = value.trim();
      if (!v) return 'Please enter your admin email address.';
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v)) return 'Enter a valid email address.';
      return '';
    },
    password(value) {
      if (!value) return 'Please enter your admin password.';
      if (value.length < 6) return 'Password must be at least 6 characters.';
      return '';
    }
  };

  function setError(name, message) {
    const input = form.elements[name];
    const out   = document.getElementById(`${name}-error`);
    if (!input || !out) return;
    out.textContent = message;
    input.setAttribute('aria-invalid', message ? 'true' : 'false');
  }

  function validateField(name) {
    const input   = form.elements[name];
    const message = rules[name](input.value, input);
    setError(name, message);
    return message === '';
  }

  function validateAll() {
    let firstInvalid = null;
    Object.keys(rules).forEach((name) => {
      if (!validateField(name) && !firstInvalid) firstInvalid = form.elements[name];
    });
    if (firstInvalid) firstInvalid.focus();
    return firstInvalid === null;
  }

  function showAlert(message, type = 'error') {
    alertBox.className = 'form-alert' + (message ? ` is-${type}` : '');
    alertBox.textContent = message;
  }

  function setLoading(isLoading) {
    submitBtn.disabled   = isLoading;
    btnLabel.textContent = isLoading ? 'Verifying…' : 'Sign In to Admin Panel';
  }

  Object.keys(rules).forEach((name) => {
    const input = form.elements[name];
    input.addEventListener('blur', () => validateField(name));
    input.addEventListener('input', () => {
      if (input.getAttribute('aria-invalid') === 'true') validateField(name);
    });
  });

  document.querySelectorAll('.toggle-pw').forEach((btn) => {
    btn.addEventListener('click', () => {
      const input = document.getElementById(btn.dataset.target);
      const show  = input.type === 'password';
      input.type  = show ? 'text' : 'password';
      btn.setAttribute('aria-pressed', String(show));
      btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    showAlert('');

    if (!validateAll()) return;

    setLoading(true);
    let loggedIn = false;

    try {
      const response = await fetch(ENDPOINT, {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json' },
        credentials: 'same-origin'
      });

      let data = null;
      try { data = await response.json(); } catch (_) { /* ignore */ }
      if (!data) throw new Error('Invalid server response');

      if (data.success) {
        loggedIn = true;
        showAlert(data.message || 'Login successful! Opening Admin Panel…', 'success');
        setTimeout(() => { window.location.href = REDIRECT_URL; }, REDIRECT_DELAY);
      } else {
        if (data.errors) {
          Object.entries(data.errors).forEach(([name, msg]) => setError(name, msg));
        }
        showAlert(data.message || 'Invalid admin credentials.', 'error');
      }
    } catch (err) {
      showAlert('Could not reach the server. Make sure Apache and MySQL are running, then try again.', 'error');
    } finally {
      if (!loggedIn) setLoading(false);
    }
  });
})();
