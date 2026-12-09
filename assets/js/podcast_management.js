(function () {
  function initCategoryPicker() {
    var hidden = document.getElementById('category-hidden');
    var chipsEl = document.getElementById('category-chips');
    var select = document.getElementById('category-select');
    var max = 3;

    if (!hidden || !chipsEl || !select) {
      return;
    }

    var categoryLabels = {};
    Array.prototype.forEach.call(select.options, function (option) {
      if (option.value) {
        categoryLabels[option.value] = option.text;
      }
    });
    var removeLabel = select.getAttribute('data-remove-label') || 'Eliminar categoría %s';

    var selected = hidden.value
      ? hidden.value.split(',').map(function (value) { return value.trim(); }).filter(Boolean)
      : [];

    function removeCategory(category) {
      selected = selected.filter(function (item) {
        return item !== category;
      });
      render();
    }

    function render() {
      chipsEl.innerHTML = '';

      selected.forEach(function (category) {
        var chip = document.createElement('span');
        chip.className = 'chip';
        var label = Object.prototype.hasOwnProperty.call(categoryLabels, category)
          ? categoryLabels[category]
          : category;
        chip.appendChild(document.createTextNode(label + ' '));

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'chip-remove';
        button.textContent = '×';
        button.setAttribute('aria-label', removeLabel.replace('%s', function () { return label; }));
        button.addEventListener('click', function () {
          removeCategory(category);
        });

        chip.appendChild(button);
        chipsEl.appendChild(chip);
      });

      hidden.value = selected.join(', ');
      select.disabled = selected.length >= max;
      select.value = '';
    }

    select.addEventListener('change', function () {
      if (!select.value || selected.length >= max) {
        select.value = '';
        return;
      }

      if (selected.indexOf(select.value) === -1) {
        selected.push(select.value);
      }

      render();
    });

    render();
  }

  function initImagePreviews() {
    function showPreview(preview, source) {
      var placeholder = document.getElementById(preview.id.replace('-preview', '-placeholder'));

      if (source === '') {
        preview.removeAttribute('src');
      } else {
        preview.src = source;
      }
      preview.hidden = source === '';
      if (placeholder) {
        placeholder.hidden = source !== '';
      }
    }

    document.querySelectorAll('[data-image-preview]').forEach(function (input) {
      var preview = document.getElementById(input.dataset.imagePreview);
      if (!preview) {
        return;
      }

      if (preview.dataset.errorHandler !== 'true') {
        preview.dataset.errorHandler = 'true';
        preview.addEventListener('error', function () {
          showPreview(preview, '');
        });
      }

      if (input.type === 'file') {
        input.addEventListener('change', function () {
          var file = input.files && input.files[0];
          if (!file || !file.type.startsWith('image/')) {
            return;
          }

          var reader = new FileReader();
          reader.addEventListener('load', function () {
            showPreview(preview, typeof reader.result === 'string' ? reader.result : '');
          });
          reader.readAsDataURL(file);
        });
        return;
      }

      input.addEventListener('change', function () {
        showPreview(preview, input.value.trim());
      });
    });
  }

  function initFundingEditor() {
    var editor = document.querySelector('[data-funding-editor]');
    var rows = editor && editor.querySelector('[data-funding-rows]');
    var addButton = editor && editor.querySelector('[data-add-funding]');
    var template = document.getElementById('funding-row-template');
    if (!editor || !rows || !addButton || !template) {
      return;
    }

    var maxLinks = Number(editor.dataset.maxLinks || 5);
    var removeLabel = editor.dataset.removeLabel || 'Eliminar enlace de apoyo';

    function updateControls() {
      var currentRows = rows.querySelectorAll('.funding-row');
      addButton.disabled = currentRows.length >= maxLinks;
      currentRows.forEach(function (row, index) {
        var removeButton = row.querySelector('[data-remove-funding]');
        if (removeButton) {
          removeButton.setAttribute('aria-label', removeLabel + ' ' + (index + 1));
        }
      });
    }

    rows.addEventListener('click', function (event) {
      var removeButton = event.target.closest('[data-remove-funding]');
      if (!removeButton) {
        return;
      }
      var row = removeButton.closest('.funding-row');
      if (row) {
        row.remove();
      }
      if (!rows.querySelector('.funding-row')) {
        rows.appendChild(template.content.cloneNode(true));
      }
      updateControls();
    });

    addButton.addEventListener('click', function () {
      if (rows.querySelectorAll('.funding-row').length >= maxLinks) {
        return;
      }
      rows.appendChild(template.content.cloneNode(true));
      updateControls();
      var addedRows = rows.querySelectorAll('.funding-row');
      var firstInput = addedRows[addedRows.length - 1].querySelector('input');
      if (firstInput) {
        firstInput.focus();
      }
    });

    updateControls();
  }

  function initPage() {
    initCategoryPicker();
    initImagePreviews();
    initFundingEditor();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initPage);
  } else {
    initPage();
  }
}());
