( function () {
	var button = document.getElementById( 'perfdd-copy-diagnostics' );
	var area = document.getElementById( 'perfdd-diagnostics' );
	var result = document.getElementById( 'perfdd-copy-result' );
	if ( ! button || ! area || ! result ) {
		return;
	}
	var text = window.perfddDiagnostics || {};
	button.hidden = false;

	function legacyCopy() {
		area.select();
		try {
			return document.execCommand( 'copy' );
		} catch ( e ) {
			return false;
		}
	}

	function show( ok ) {
		result.textContent = ok ? text.copied : text.manual;
	}

	button.addEventListener( 'click', function () {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( area.value ).then(
				function () {
					show( true );
				},
				function () {
					show( legacyCopy() );
				}
			);
			return;
		}
		show( legacyCopy() );
	} );
}() );
