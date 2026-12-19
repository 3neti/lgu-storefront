import { driver } from 'driver.js';
import 'driver.js/dist/driver.css';
import '../css/permit-native-tour.css';

const panel = document.querySelector('.permit-native-tour');
if (panel) {
    const key = 'permit-native-tour-panel';
    const handle = panel.querySelector('button');
    const tutorial = panel.querySelector('details');
    const target = document.querySelector(`[data-permit-tour-target="${panel.dataset.target}"]`);
    let position;
    let drag;

    function move(x, y) {
        position = {
            x: Math.min(Math.max(0, x), Math.max(0, innerWidth - panel.offsetWidth)),
            y: Math.min(Math.max(0, y), Math.max(0, innerHeight - panel.offsetHeight)),
        };
        Object.assign(panel.style, { left: `${position.x}px`, top: `${position.y}px`, right: 'auto', bottom: 'auto' });
    }

    function save() {
        sessionStorage.setItem(key, JSON.stringify({ position, tutorialOpen: tutorial.open }));
    }

    const saved = JSON.parse(sessionStorage.getItem(key) || '{}');
    tutorial.open = saved.tutorialOpen === true;
    panel.hidden = false;
    if (Number.isFinite(saved.position?.x) && Number.isFinite(saved.position?.y)) {
        move(saved.position.x, saved.position.y);
    }

    handle.addEventListener('pointerdown', event => {
        if (!event.isPrimary || event.button !== 0) return;
        const rect = panel.getBoundingClientRect();
        drag = { x: event.clientX - rect.left, y: event.clientY - rect.top };
        handle.setPointerCapture(event.pointerId);
    });
    handle.addEventListener('pointermove', event => {
        if (drag && handle.hasPointerCapture(event.pointerId)) move(event.clientX - drag.x, event.clientY - drag.y);
    });
    handle.addEventListener('lostpointercapture', () => {
        drag = null;
        save();
    });
    handle.addEventListener('keydown', event => {
        const offset = { ArrowLeft: [-24, 0], ArrowRight: [24, 0], ArrowUp: [0, -24], ArrowDown: [0, 24] }[event.key];
        if (!offset) return;
        event.preventDefault();
        const rect = panel.getBoundingClientRect();
        move(rect.left + offset[0], rect.top + offset[1]);
        save();
    });
    new ResizeObserver(() => {
        if (position) move(position.x, position.y);
    }).observe(panel);
    window.addEventListener('resize', () => {
        if (position) move(position.x, position.y);
    });
    tutorial.addEventListener('toggle', save);
    panel.querySelectorAll('a').forEach(link => link.addEventListener('click', save));

    if (target) {
        driver({
            allowPageInteraction: true,
            allowScroll: true,
            allowKeyboardControl: false,
            scrollIntoView: false,
            animate: false,
            overlayOpacity: 0,
            stagePadding: 6,
        }).highlight({ element: target });
    }
}
