/**
 * Rights lists of the settings and access key pages: counter and "whole group" box of each group,
 * and a ticked box switches the ready-made choice to "Choose precisely".
 */
(function () {
  document.querySelectorAll('[data-mintymcpserver-rights]').forEach(function (container) {
    var presetField = container.getAttribute('data-preset-field');
    var countLabel = container.getAttribute('data-count-label') || '';

    var chooseCustom = function () {
      if (!presetField) {
        return;
      }
      var custom = document.querySelector('input[name="' + presetField + '"][value="custom"]');
      if (custom) {
        custom.checked = true;
      }
    };

    container.querySelectorAll('[data-mintymcpserver-group]').forEach(function (group) {
      var boxes = group.querySelectorAll('[data-mintymcpserver-right]:not(:disabled)');
      var toggle = group.querySelector('[data-mintymcpserver-group-toggle]');
      var count = group.querySelector('[data-mintymcpserver-count]');

      var refresh = function () {
        var ticked = 0;
        boxes.forEach(function (box) {
          ticked += box.checked ? 1 : 0;
        });
        if (count) {
          count.textContent = ticked + ' / ' + boxes.length;
          count.setAttribute('aria-label', countLabel.replace('%checked%', ticked).replace('%total%', boxes.length));
        }
        if (toggle) {
          toggle.checked = boxes.length > 0 && ticked === boxes.length;
          toggle.indeterminate = ticked > 0 && ticked < boxes.length;
        }
      };

      boxes.forEach(function (box) {
        box.addEventListener('change', function () {
          refresh();
          chooseCustom();
        });
      });
      if (toggle) {
        toggle.addEventListener('change', function () {
          boxes.forEach(function (box) {
            box.checked = toggle.checked;
          });
          refresh();
          chooseCustom();
        });
      }
      refresh();
    });
  });
})();
