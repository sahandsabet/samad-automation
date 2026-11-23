// ======(Toast)======
window.showToast = function (message, type = 'success', title = null) {
  const container = document.getElementById('toast-container');
  if (!container || !message) return;

  const isSuccess = type === 'success';
  const defaultTitle = isSuccess ? 'عملیات موفق' : 'خطا در انجام عملیات';

  const toast = document.createElement('div');
  toast.className = `toast ${isSuccess ? 'success' : 'error'}`;
  toast.innerHTML = `
    <div class="toast-icon">
      <i class="fa-solid ${isSuccess ? 'fa-circle-check' : 'fa-circle-exclamation'}"></i>
    </div>
    <div class="toast-body">
      <div class="toast-title">${title || defaultTitle}</div>
      <div class="toast-msg">${message}</div>
    </div>
    <button type="button" class="toast-close" aria-label="بستن">
      <i class="fa-solid fa-xmark"></i>
    </button>
    <div class="toast-progress"></div>
  `;

  const removeToast = () => {
    toast.style.animation = 'toastSlideOut 0.35s ease forwards';
    setTimeout(() => toast.remove(), 350);
  };

  toast.querySelector('.toast-close').addEventListener('click', removeToast);
  container.appendChild(toast);

  setTimeout(removeToast, 6500); // 6.5 seconds
};

document.addEventListener('DOMContentLoaded', () => {
  // ======(Notifications)======
  const toastNodes = document.querySelectorAll('[data-toast-msg]');
  toastNodes.forEach((node) => {
    const msg = node.getAttribute('data-toast-msg');
    const type = node.getAttribute('data-toast-type') || 'success';
    if (msg) window.showToast(msg, type);
  });

  // ======(Priority List)======
  const list = document.getElementById('priority-list');
  if (list) {
    let dragged = null;

    list.addEventListener('dragstart', (e) => {
      dragged = e.target.closest('.priority-item');
      if (!dragged) return;
      dragged.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', '');
    });

    list.addEventListener('dragover', (e) => {
      e.preventDefault();
      const target = e.target.closest('.priority-item');
      if (!dragged || !target || target === dragged) return;
      const rect = target.getBoundingClientRect();
      const after = (e.clientY - rect.top) > rect.height / 2;
      list.insertBefore(dragged, after ? target.nextSibling : target);
    });

    list.addEventListener('dragend', () => {
      if (dragged) dragged.classList.remove('dragging');
      dragged = null;
    });

    list.addEventListener('click', (e) => {
      const item = e.target.closest('.priority-item');
      if (!item) return;
      if (e.target.closest('.up') && item.previousElementSibling) {
        list.insertBefore(item, item.previousElementSibling);
      }
      if (e.target.closest('.down') && item.nextElementSibling) {
        list.insertBefore(item.nextElementSibling, item);
      }
    });
  }

  // ======(Password Visiblity)======
  document.querySelectorAll('.toggle-pass').forEach((btn) => {
    btn.addEventListener('click', () => {
      const input = btn.parentElement.querySelector('input');
      const icon = btn.querySelector('i');
      if (!input) return;
      const isPass = input.type === 'password';
      input.type = isPass ? 'text' : 'password';
      icon.classList.toggle('fa-eye', !isPass);
      icon.classList.toggle('fa-eye-slash', isPass);
    });
  });

  // ======(Loading)======
  document.querySelectorAll('form[data-loading]').forEach((form) => {
    form.addEventListener('submit', () => {
      const btn = form.querySelector('button[type="submit"]');
      if (btn && !btn.disabled) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> در حال پردازش...';
      }
    });
  });
});