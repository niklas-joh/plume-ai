// Shared lightbox for every PR's screenshots. Reads slides.json next to the
// page; all text goes in through textContent, never innerHTML. A slide may
// list `boxes` (changed areas in image pixels, `w` and `h` being the image
// size); they are drawn as outlines over both images, in percentages so they
// follow the image when it scales. The "Highlight" button (or the H key)
// shows and hides them.
( function () {
	let slides = [];
	let i = 0;
	const lb = document.getElementById( 'lb' );
	const stage = document.getElementById( 'stage' );
	const grid = document.getElementById( 'grid' );

	function num( v ) {
		const n = Number( v );
		return Number.isFinite( n ) ? n : 0;
	}

	// Outlines for one slide, sized in percent of the image so they scale with it.
	function boxes( s ) {
		const w = num( s.w ),
			h = num( s.h ),
			out = [];
		if ( w <= 0 || h <= 0 || ! Array.isArray( s.boxes ) ) {
			return out;
		}
		s.boxes.forEach( function ( b ) {
			const x = Math.max( 0, num( b.x ) ),
				y = Math.max( 0, num( b.y ) ),
				bw = Math.min( w - x, num( b.w ) ),
				bh = Math.min( h - y, num( b.h ) );
			if ( bw <= 0 || bh <= 0 ) {
				return;
			}
			const d = document.createElement( 'div' );
			d.className = 'box';
			d.style.left = ( x / w ) * 100 + '%';
			d.style.top = ( y / h ) * 100 + '%';
			d.style.width = ( bw / w ) * 100 + '%';
			d.style.height = ( bh / h ) * 100 + '%';
			out.push( d );
		} );
		return out;
	}

	function fig( src, label, solo, marks ) {
		const f = document.createElement( 'figure' ),
			frame = document.createElement( 'div' ),
			im = document.createElement( 'img' ),
			c = document.createElement( 'figcaption' );
		if ( solo ) {
			f.className = 'solo';
		}
		frame.className = 'frame';
		im.src = src;
		im.alt = label;
		c.textContent = label;
		frame.appendChild( im );
		( marks || [] ).forEach( function ( m ) {
			frame.appendChild( m );
		} );
		f.appendChild( frame );
		f.appendChild( c );
		return f;
	}

	function show( k ) {
		i = ( k + slides.length ) % slides.length;
		const s = slides[ i ];
		stage.textContent = '';
		if ( s.before ) {
			stage.appendChild(
				fig( s.before, 'Before (main)', false, boxes( s ) )
			);
		}
		stage.appendChild(
			fig(
				s.after,
				s.before ? 'After (this PR)' : 'After (new screen)',
				! s.before,
				s.before ? boxes( s ) : []
			)
		);
		const n = stage.querySelectorAll( 'figure:last-child .box' ).length;
		let note = '';
		if ( s.sizeChanged ) {
			note = ' (the screen size changed)';
		} else if ( n ) {
			note = ' (' + n + ( n === 1 ? ' area' : ' areas' ) + ' outlined)';
		}
		document.getElementById( 'cap' ).textContent = s.title + note;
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

	// Added here, not in index.html, so a page copied before this button
	// existed gets it too.
	const hl = document.createElement( 'button' );
	hl.type = 'button';
	hl.id = 'hl';
	hl.setAttribute( 'aria-pressed', 'true' );
	hl.textContent = 'Highlight';
	function toggleHighlight() {
		const off = lb.classList.toggle( 'hl-off' );
		hl.setAttribute( 'aria-pressed', off ? 'false' : 'true' );
	}
	hl.onclick = toggleHighlight;
	document
		.getElementById( 'bar' )
		.insertBefore( hl, document.getElementById( 'prev' ) );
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
		} else if ( e.key === 'h' || e.key === 'H' ) {
			toggleHighlight();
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
