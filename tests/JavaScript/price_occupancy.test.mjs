// Run with: node --test tests/JavaScript/price_occupancy.test.mjs
// The number of persons of a room price as the form presents it for each calculation type
// (price_occupancy_controller.js): required and exact per person, "up to" with a surcharge, and
// optional for a flat price or a price per room without surcharge, which then serves every party.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../assets/controllers/price_occupancy_controller.js', import.meta.url), 'utf8');
const classStart = source.indexOf('export default class');
assert.notEqual(classStart, -1);

const PriceOccupancyController = runInNewContext(`(${source.slice(classStart).replace('export default ', '')})`, {
    Controller: class {},
    document: { documentElement: { lang: 'de' } },
});

/** An element with the parts of the DOM the controller touches */
function element(properties = {}) {
    const classes = new Set(properties.hidden ? ['d-none'] : []);
    return {
        value: '',
        textContent: '',
        disabled: false,
        required: false,
        placeholder: '',
        checked: false,
        dataset: {},
        classList: {
            toggle: (name, force) => (force ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        },
        ...properties,
    };
}

/** A controller on the room fieldset of the price form, with `calcType` checked */
function form({ calcType, persons = '', surcharge = '' }) {
    const controller = new PriceOccupancyController();
    const texts = { exact: 'genau', upTo: 'bis zu' };
    Object.assign(controller, {
        calcTypeTargets: ['per_person', 'per_room', 'flat'].map((value) => element({ value, checked: value === calcType })),
        hasCategoryTarget: false,
        unitTextTargets: [],
        hasSurchargeTarget: true,
        surchargeTarget: element({ value: surcharge }),
        hasPriceTarget: true,
        priceTarget: element({ value: '80,00' }),
        hasPersonsTarget: true,
        // Required, as the form had it for every room price before the calculation type decided.
        personsTarget: element({ value: persons, required: true, dataset: { placeholderAny: 'alle' } }),
        personsRequiredTargets: [element()],
        personsScopeTargets: [element({ dataset: texts })],
        personsHelpTargets: [element({ dataset: { exact: 'help exact', upTo: 'help up to', optional: 'help optional' } })],
        disabledHintTarget: element(),
        exactHintTarget: element({ hidden: true }),
        exampleTarget: element({ hidden: true }),
        exampleValue: '__PERSONS__: __BASE__ + 2 × __SURCHARGE__ = __TOTAL__',
        exampleDayValue: '',
    });
    controller.update();

    const field = controller.personsTarget;
    return {
        controller,
        required: field.required,
        placeholder: field.placeholder,
        star: controller.personsRequiredTargets[0].classList.contains('required'),
        scope: controller.personsScopeTargets[0].classList.contains('d-none') ? null : controller.personsScopeTargets[0].textContent,
        help: controller.personsHelpTargets[0].textContent,
    };
}

test('a price per person needs exactly its number of persons', () => {
    const state = form({ calcType: 'per_person', persons: '2' });

    assert.equal(state.required, true);
    assert.equal(state.star, true);
    assert.equal(state.placeholder, '');
    assert.equal(state.scope, 'genau');
    assert.equal(state.help, 'help exact');
});

test('a flat price may leave the number of persons open and then serves every party', () => {
    const state = form({ calcType: 'flat' });

    assert.equal(state.required, false);
    assert.equal(state.star, false);
    assert.equal(state.placeholder, 'alle');
    assert.equal(state.scope, null, 'an empty field says "exactly" nothing');
    assert.equal(state.help, 'help optional');
});

test('a flat price with a number of persons is for exactly that party', () => {
    const state = form({ calcType: 'flat', persons: '1' });

    assert.equal(state.required, false);
    assert.equal(state.scope, 'genau');
    assert.equal(state.help, 'help optional');
});

test('a price per room without surcharge may leave the number of persons open', () => {
    const state = form({ calcType: 'per_room' });

    assert.equal(state.required, false);
    assert.equal(state.placeholder, 'alle');
    assert.equal(state.help, 'help optional');
});

test('a price per room with a surcharge needs the number of persons it includes', () => {
    const state = form({ calcType: 'per_room', persons: '2', surcharge: '15' });

    assert.equal(state.required, true);
    assert.equal(state.star, true);
    assert.equal(state.placeholder, '');
    assert.equal(state.scope, 'bis zu');
    assert.equal(state.help, 'help up to');
});

test('switching from a flat price to one per person makes the number of persons required again', () => {
    const { controller } = form({ calcType: 'flat' });
    controller.calcTypeTargets.forEach((radio) => {
        radio.checked = 'per_person' === radio.value;
    });

    controller.update();

    assert.equal(controller.personsTarget.required, true);
    assert.equal(controller.personsTarget.placeholder, '');
    assert.equal(controller.personsRequiredTargets[0].classList.contains('required'), true);
    assert.equal(controller.personsScopeTargets[0].classList.contains('d-none'), false);
    assert.equal(controller.personsHelpTargets[0].textContent, 'help exact');
});
