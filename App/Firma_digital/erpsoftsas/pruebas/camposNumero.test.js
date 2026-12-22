// node pruebas/camposNumero.test.js
const assert = require('assert');
const { soloDigitos, alEscribir } = require('../core/camposNumero.js');
const casos = [
    ['12345678', true, '12345678'], ['12.345.678', true, '12345678'], [' 12 345 678 ', true, '12345678'],
    ['900123456-7', true, '900123456'], ['900.123.456 - 7', true, '900123456'], ['900123456-', true, '900123456'],
    ['12a34e5', true, '12345'], ['-5', true, '5'], ['', true, ''], [null, true, ''],
    ['310-123-4567', false, '3101234567'], ['+57 310 123 4567', false, '573101234567'], ['310123456-7', false, '3101234567'],
];
casos.forEach(([texto, doc, espera]) => assert.strictEqual(soloDigitos(texto, doc), espera, JSON.stringify(texto)));
// Tecla por tecla, como lo hace una persona: lo que queda en el campo es lo que recibe la tecla siguiente. '<' borra.
const teclas = [
    ['52123456-7', '52123456'], ['900123456-7', '900123456'], ['900.123.456-7', '900123456'], ['900123456 - 7', '900123456'],
    ['900123456-78', '900123456'], ['52-123-456', '52123456'], ['52123456', '52123456'], ['900123456-<9', '900123459'],
];
teclas.forEach(([escribe, espera]) => {
    let campo = { valor: '', base: '' };
    for (const x of escribe) { campo = alEscribir(x === '<' ? campo.valor.slice(0, -1) : campo.valor + x, campo.base); }
    assert.strictEqual(campo.valor, espera, 'tecleado ' + escribe);
});
console.log(casos.length + teclas.length + ' casos bien');
