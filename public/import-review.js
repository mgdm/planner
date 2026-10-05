'use strict';

document.querySelectorAll('.ingredient-review-card').forEach((card) => {
    const details = card.querySelector('.new-ingredient-details');

    card.querySelectorAll('input[type="radio"][name$="[choice]"]').forEach((choice) => {
        choice.addEventListener('change', () => {
            if (choice.checked) {
                details.open = choice.value === 'new';
            }
        });
    });
});
