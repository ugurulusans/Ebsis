(function () {
  'use strict';
  document.addEventListener('DOMContentLoaded', function () {
    var yearInput = document.querySelector('input[name="ebsis_year"]');
    if (yearInput && !yearInput.value) {
      yearInput.value = String(new Date().getFullYear() - 1);
    }
  });
})();
