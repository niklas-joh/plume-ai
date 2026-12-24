import { useEffect, useRef, useState } from '@wordpress/element';

// The width the page is laid out at, and how much of its height shows at once.
const SIZES = {
	laptop: { width: 1280, height: 860 },
	phone: { width: 390, height: 760 },
};

/**
 * The real page in a frame laid out at laptop or phone width, scaled to fit.
 *
 * @param {Object} props
 * @param {string} props.url   Page to show.
 * @param {string} props.size  `laptop` or `phone`.
 * @param {string} props.title Frame title for screen readers.
 * @return {ReactElement} The framed page.
 * @example
 * <PreviewFrame url={ previewUrl } size="phone" title="Preview" />
 */
export default function PreviewFrame( { url, size, title } ) {
	const stageRef = useRef( null );
	const [ room, setRoom ] = useState( 0 );
	const { width, height } = SIZES[ size ];

	useEffect( () => {
		const stage = stageRef.current;
		const measure = () => setRoom( stage.clientWidth );
		measure();
		if ( ! window.ResizeObserver ) {
			return;
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( stage );
		return () => observer.disconnect();
	}, [] );

	const scale = room ? Math.min( 1, room / width ) : 1;

	return (
		<div
			ref={ stageRef }
			className="plume-page-frame"
			style={ { height: height * scale } }
		>
			{ /* No forms, pop-ups or leaving the frame. The page's own scripts still run, so this is not a security boundary. */ }
			<iframe
				key={ url }
				src={ url }
				title={ title }
				sandbox="allow-same-origin allow-scripts"
				style={ {
					width,
					height,
					transform: `scale(${ scale })`,
					marginInlineStart: room
						? Math.max( 0, ( room - width * scale ) / 2 )
						: 0,
				} }
			/>
		</div>
	);
}
