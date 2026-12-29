document.addEventListener('DOMContentLoaded', () => {
  const search = document.querySelector('.table-search input');
  if (search) {
    search.addEventListener('input', (event) => {
      const term = event.target.value.toLowerCase();
      document.querySelectorAll('tbody tr').forEach((row) => {
        row.style.display = row.textContent.toLowerCase().includes(term) ? '' : 'none';
      });
    });
  }
});
