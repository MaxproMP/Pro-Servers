'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { vistaCompartida } = require('../lib/acceso');

test('la vista compartida no expone el correo del dueño, el contenedor ni la lista de invitados', () => {
    const v = vistaCompartida({ id: 's1', name: 'Survival', email: 'dueno@x.com', containerId: 'abc', members: [{ uid: 'a' }] }, 'maxpro');
    assert.deepEqual(v, { id: 's1', name: 'Survival', shared: true, owner: 'maxpro' });
});
