(function () {
  'use strict';

  function initNav() {
    var nav = document.querySelector('.nav');
    var toggle = document.querySelector('[data-nav-toggle]');
    if (toggle && nav) {
      toggle.addEventListener('click', function (e) {
        e.stopPropagation();
        var open = nav.classList.toggle('open');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
      document.addEventListener('click', function (e) {
        if (!nav.contains(e.target) && !toggle.contains(e.target)) nav.classList.remove('open');
      });
    }
    if (nav) {
      var path = location.pathname.replace(/\/$/, '');
      var best = null, bestLen = 0;
      nav.querySelectorAll('a').forEach(function (a) {
        var href = (a.getAttribute('href') || '').split('?')[0].replace(/\/$/, '');
        if (!href) return;
        if (path === href || (href !== '' && path.indexOf(href + '/') === 0)) {
          if (href.length > bestLen) { best = a; bestLen = href.length; }
        }
      });
      if (best && bestLen > 1) best.classList.add('active');
    }
  }

  function initHeader() {
    var header = document.querySelector('.site-header');
    if (!header) return;
    var onScroll = function () {
      header.classList.toggle('is-scrolled', window.scrollY > 8);
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
  }

  document.addEventListener('click', function (e) {
    var copy = e.target.closest('[data-copy]');
    if (copy) {
      var text = copy.getAttribute('data-copy') || '';
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text);
      } else {
        var ta = document.createElement('textarea');
        ta.value = text; document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); } catch (err) {}
        document.body.removeChild(ta);
      }
      var old = copy.textContent;
      copy.textContent = '已复制';
      setTimeout(function () { copy.textContent = old; }, 1200);
    }
    var pw = e.target.closest('[data-reveal]');
    if (pw) {
      var input = document.querySelector(pw.getAttribute('data-reveal'));
      if (input) input.type = input.type === 'password' ? 'text' : 'password';
    }
  });

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (form.hasAttribute('data-confirm')) {
      if (!window.confirm(form.getAttribute('data-confirm') || '确定执行该操作？')) e.preventDefault();
    }
    var btn = form.querySelector('button[type=submit]');
    if (btn && !btn.disabled) {
      setTimeout(function () { btn.disabled = true; }, 0);
      setTimeout(function () { btn.disabled = false; }, 3000);
    }
  });

  document.querySelectorAll('[data-tld]').forEach(function (chip) {
    chip.addEventListener('click', function () {
      var input = document.querySelector('input[name="keyword"]');
      if (!input) return;
      input.value = (input.value.split('.')[0] || '') + '.' + chip.getAttribute('data-tld');
      document.querySelectorAll('[data-tld]').forEach(function (c) { c.classList.remove('active'); });
      chip.classList.add('active');
      input.focus();
    });
  });

  document.querySelectorAll('form').forEach(function (form) {
    form.addEventListener('blur', function (e) {
      var el = e.target;
      if (!el.matches || !el.matches('input[required], textarea[required], select[required]')) return;
      el.style.borderColor = el.value.trim() === '' ? '#eab0a9' : '';
    }, true);
  });

  initNav();
  initHeader();
})();
