// Shared lightbox for every PR's screenshots. Reads slides.json next to the
// page; all text goes in through textContent, never innerHTML.
( function () {
	let slides = [];
	let i = 0;
	const lb = document.getElementById( 'lb' );
	const stage = document.getElementById( 'stage' );
	const grid = document.getElementById( 'grid' );

	function fig( src, label, solo ) {
		const f = document.createElement( 'figure' ),
			im = document.createElement( 'img' ),
			c = document.createElement( 'figcaption' );
		if ( solo ) {
			f.className = 'solo';
		}
		im.src = src;
		im.alt = label;
		c.textContent = label;
		f.appendChild( im );
		f.appendChild( c );
		return f;
	}

	function show( k ) {
		i = ( k + slides.length ) % slides.length;
		const s = slides[ i ];
		stage.textContent = '';
		if ( s.before ) {
			stage.appendChild( fig( s.before, 'Before (main)', false ) );
		}
		stage.appendChild(
			fig(
				s.after,
				s.before ? 'After (this PR)' : 'After (new screen)',
				! s.before
			)
		);
		document.getElementById( 'cap' ).textContent = s.title;
		document.getElementById( 'n' ).textContent =
			i + 1 + ' / ' + slides.length;
	}

	function close() {
		lb.classList.remove( 'on' );
	}

	function thumb( s, k ) {
		const b = document.createElement( 'button' ),
			im = document.createElement( 'img' ),
			t = document.createElement( 'span' );
		b.type = 'button';
		im.loading = 'lazy';
		im.src = s.after;
		im.alt = '';
		t.textContent = s.title;
		b.appendChild( im );
		b.appendChild( t );
		b.addEventListener( 'click', function () {
			lb.classList.add( 'on' );
			show( k );
		} );
		return b;
	}

	document.getElementById( 'prev' ).onclick = function () {
		show( i - 1 );
	};
	document.getElementById( 'next' ).onclick = function () {
		show( i + 1 );
	};
	document.getElementById( 'x' ).onclick = close;
	document.addEventListener( 'keydown', function ( e ) {
		if ( ! lb.classList.contains( 'on' ) ) {
			return;
		}
		if ( e.key === 'ArrowRight' ) {
			show( i + 1 );
		} else if ( e.key === 'ArrowLeft' ) {
			show( i - 1 );
		} else if ( e.key === 'Escape' ) {
			close();
		}
	} );
	let x0 = null;
	lb.addEventListener(
		'touchstart',
		function ( e ) {
			x0 = e.touches[ 0 ].clientX;
		},
		{ passive: true }
	);
	lb.addEventListener( 'touchend', function ( e ) {
		if ( x0 === null ) {
			return;
		}
		const d = e.changedTouches[ 0 ].clientX - x0;
		x0 = null;
		if ( Math.abs( d ) > 50 ) {
			show( i + ( d < 0 ? 1 : -1 ) );
		}
	} );

	fetch( 'slides.json' )
		.then( function ( r ) {
			return r.json();
		} )
		.then( function ( d ) {
			slides = d.slides || [];
			document.getElementById( 'title' ).textContent =
				'PR #' +
				Number( d.pr ) +
				' — ' +
				slides.length +
				' changed screenshot(s)';
			slides.forEach( function ( s, k ) {
				grid.appendChild( thumb( s, k ) );
			} );
		} )
		.catch( function () {
			document.getElementById( 'title' ).textContent =
				'Could not load the screenshots.';
		} );
} )();
