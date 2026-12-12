'use strict';

document.addEventListener('DOMContentLoaded', () => {
  const passInput = document.getElementById('loginPass');
  const toggleBtn = document.getElementById('toggleLoginPass');
  const toggleIcon = document.getElementById('toggleLoginPassIcon');
  const loginForm = document.getElementById('loginForm');
  const submitBtn = document.getElementById('loginSubmitBtn');

  if (passInput && toggleBtn && toggleIcon) {
    toggleBtn.addEventListener('click', () => {
      const show = passInput.type === 'password';
      passInput.type = show ? 'text' : 'password';
      toggleBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
      toggleBtn.setAttribute('aria-label', show ? 'Ocultar contraseña' : 'Mostrar contraseña');
      toggleIcon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
      passInput.focus({ preventScroll: true });
    });
  }

  if (loginForm && submitBtn) {
    loginForm.addEventListener('submit', () => {
      if (typeof loginForm.checkValidity === 'function' && !loginForm.checkValidity()) {
        return;
      }
      submitBtn.dataset.submitting = '1';
      submitBtn.style.opacity = '0.9';
    });
  }
});
