/*
 * QUE UN NÚMERO NO CAMBIE SOLO (2026-12-22)
 *
 * Con el cursor en un <input type="number">, la rueda del mouse y las flechas del
 * teclado le suman o le restan 1. Alguien escribía su cédula, bajaba la página y
 * quedaba inscrito con la cédula menos 1, sin darse cuenta (dos casos en Paipa).
 *
 *   type="number"        la rueda desplaza la página y las flechas no hacen nada.
 *   data-solo-digitos    campo de TEXTO que solo deja números: documentos, DV y
 *                        teléfonos, que no son cantidades. Con el valor "documento",
 *                        al pegar o escribir un NIT con su dígito de verificación
 *                        (900123456-7) se quita el dígito.
 *
 * Lo cargan index.php y dist/menu.php (todas las pantallas internas).
 */
(function (raiz) {

    /** Solo los números de un texto. */
    function soloDigitos(texto, esDocumento) {
        texto = String(texto == null ? '' : texto).trim();
        if (esDocumento) { texto = texto.replace(/(\d)\s*[-–]\s*\d$/, '$1'); }
        return texto.replace(/\D/g, '');
    }

    /**
     * Un documento que se está ESCRIBIENDO. El guion no se ve en el campo, así que se
     * recuerda lo que había antes de él (base): los números que siguen son el dígito
     * de verificación y no se le pegan al documento. Con menos de 6 números el guion
     * solo separa (52-123-456).
     */
    function alEscribir(texto, base) {
        var limpio = soloDigitos(texto, true);
        if (base && (limpio === base || (limpio.length === base.length + 1 && limpio.indexOf(base) === 0))) { return { valor: base, base: base }; }
        return { valor: limpio, base: limpio.length >= 6 && /[-–]\s*$/.test(String(texto)) ? limpio : '' };
    }

    if (typeof module !== 'undefined' && module.exports) { module.exports = { soloDigitos: soloDigitos, alEscribir: alEscribir }; return; }
    if (raiz.__erpCamposNumero) { return; }
    raiz.__erpCamposNumero = true;

    function esNumerico(el) { return !!el && el.tagName === 'INPUT' && el.type === 'number'; }

    document.addEventListener('wheel', function (e) {
        // Al soltar el campo, el navegador ya no le cambia el valor y la página baja.
        if (esNumerico(e.target) && e.target === document.activeElement) { e.target.blur(); }
    }, { capture: true, passive: true });

    document.addEventListener('keydown', function (e) {
        if (esNumerico(e.target) && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) { e.preventDefault(); }
    }, true);

    // En captura: cuando corren los manejadores de la pantalla, el valor ya está limpio.
    document.addEventListener('input', function (e) {
        var el = e.target;
        if (!el || !el.hasAttribute || !el.hasAttribute('data-solo-digitos')) { return; }
        var limpio;
        if (el.getAttribute('data-solo-digitos') === 'documento') {
            var r = alEscribir(el.value, el.__erpAntesDelGuion);
            el.__erpAntesDelGuion = r.base;
            limpio = r.valor;
        } else {
            limpio = soloDigitos(el.value);
        }
        if (limpio === el.value) { return; }
        var antesDelCursor = soloDigitos(el.value.slice(0, el.selectionStart || 0)).length;
        el.value = limpio;
        var pos = Math.min(antesDelCursor, limpio.length);
        try { el.setSelectionRange(pos, pos); } catch (err) { /* algunos navegadores no dejan */ }
    }, true);

    document.addEventListener('focusout', function (e) { if (e.target && e.target.__erpAntesDelGuion) { e.target.__erpAntesDelGuion = ''; } }, true);

})(typeof window !== 'undefined' ? window : this);
