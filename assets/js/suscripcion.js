( function () {
	'use strict';

	var inicio = window.performance && performance.now ? performance.now() : 0;

	function iniciar( form ) {
		var estado = form.querySelector( '[data-asr-sus-estado]' );
		var boton = form.querySelector( 'button[type="submit"]' );

		function limpiar() {
			Array.prototype.forEach.call( form.querySelectorAll( '[aria-invalid]' ), function ( c ) {
				c.removeAttribute( 'aria-invalid' );
			} );
		}

		function decir( texto, error ) {
			estado.textContent = texto;
			estado.classList.toggle( 'asr-sus-error', !! error );
		}

		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			limpiar();
			decir( '', false );
			boton.disabled = true;

			var ms = window.performance && performance.now ? Math.round( performance.now() - inicio ) : 0;
			var cuerpo = {
				email: form.elements.email.value,
				medio: form.elements.medio.value,
				consentimiento: form.elements.consentimiento.checked,
				idioma: form.getAttribute( 'data-idioma' ),
				web: form.elements.web.value,
				ms: ms,
			};

			fetch( form.getAttribute( 'data-endpoint' ), {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( cuerpo ),
				credentials: 'omit',
			} )
				.then( function ( r ) {
					return r.json().then( function ( d ) {
						return { ok: r.ok, datos: d };
					} );
				} )
				.then( function ( res ) {
					var d = res.datos || {};
					decir( d.mensaje || '', ! res.ok );
					if ( res.ok ) {
						form.reset();
					} else if ( d.campo && form.elements[ d.campo ] ) {
						form.elements[ d.campo ].setAttribute( 'aria-invalid', 'true' );
						form.elements[ d.campo ].focus();
					}
				} )
				.catch( function () {
					decir( form.getAttribute( 'data-idioma' ) === 'en' ? 'Something went wrong. Please try again.' : 'Algo ha fallado. Inténtalo de nuevo.', true );
				} )
				.then( function () {
					boton.disabled = false;
				} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-asr-sus]' ), iniciar );
	} );
}() );
