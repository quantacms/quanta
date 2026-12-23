(() => {
  const filter = document.querySelector('.journal .filter');
  const entries = Array.from(document.querySelectorAll('.journal .archive .list-blog-item'));
  if (!filter || !entries.length) return;

  const query = filter.querySelector('input');
  const status = filter.querySelector('[role="status"]');
  const text = entries.map(entry => ['.blog-title', '.blog-teaser']
    .map(selector => entry.querySelector(selector).textContent.trim())
    .join(' ').toLowerCase());

  function update() {
    const term = query.value.trim().toLowerCase();
    let count = 0;
    entries.forEach((entry, index) => {
      entry.hidden = !text[index].includes(term);
      if (!entry.hidden) count++;
    });
    status.textContent = count === 0 ? 'No matching entries' : count === 1 ? '1 entry' : count + ' entries';
  }

  query.addEventListener('input', update);
  filter.querySelector('button').addEventListener('click', () => {
    query.value = '';
    update();
    query.focus();
  });
  window.addEventListener('pageshow', update);
  filter.hidden = false;
  update();
})();
