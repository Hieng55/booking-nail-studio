import { defineMorphIcon } from 'morphicons/element';
import { List, ListChecks, ShoppingBag, BadgeCheck, Contact, PhoneCall } from 'lucide';

defineMorphIcon();

const icons = {
  services: { idle: List, active: ListChecks },
  selected: { idle: ShoppingBag, active: BadgeCheck },
  contact: { idle: Contact, active: PhoneCall }
};

function initialize() {
  document.querySelectorAll('morph-icon[data-nav-icon]').forEach(element => {
    const config = icons[element.dataset.navIcon];
    if (!config) return;
    element.spring = 'smooth';
    element.reducedMotion = 'user';
    element.set(element.closest('.app-tab')?.classList.contains('active') ? config.active : config.idle);
  });
}

function setActive(activeName) {
  document.querySelectorAll('morph-icon[data-nav-icon]').forEach(element => {
    const name = element.dataset.navIcon;
    const config = icons[name];
    if (config) element.morphTo(name === activeName ? config.active : config.idle, 'smooth');
  });
}

window.RoyalMorphNav = { initialize, setActive };
customElements.whenDefined('morph-icon').then(initialize);
