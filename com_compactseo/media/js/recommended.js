/**
 * Compact SEO – "use recommended value" buttons in Options.
 */
document.addEventListener('click', (ev) => {
  const button = ev.target.closest('.cs-use-recommended');
  if (!button) return;
  const input = document.getElementById(button.dataset.target);
  if (!input) return;
  input.value = button.dataset.value;
  input.dispatchEvent(new Event('change', { bubbles: true }));
  button.closest('.cs-recommended').classList.add('text-success');
  button.remove();
});
