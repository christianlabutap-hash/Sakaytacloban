/*
 * Step-by-step directions renderer.
 */
window.Sakay = window.Sakay || {};

Sakay.Instructions = (function () {
    'use strict';

    /** Render backend instruction steps (walk/board/ride/transfer/arrive). */
    function render(steps, container) {
        container.innerHTML = '';

        if (!steps || !steps.length) {
            return container;
        }

        var heading = document.createElement('h2');
        heading.textContent = 'Step-by-step directions';
        container.appendChild(heading);

        var list = document.createElement('ol');
        list.className = 'instructions';

        steps.forEach(function (step, index) {
            var item = document.createElement('li');

            var number = document.createElement('span');
            number.className = 'step-index';
            number.textContent = String(index + 1);

            var body = document.createElement('div');

            var title = document.createElement('strong');
            title.textContent = step.title || '';

            var detail = document.createElement('p');
            detail.textContent = step.detail || '';

            body.appendChild(title);
            body.appendChild(detail);

            item.appendChild(number);
            item.appendChild(body);
            list.appendChild(item);
        });

        container.appendChild(list);

        return container;
    }

    return { render: render };
})();
