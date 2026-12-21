// Stub for @wordpress/components — not installed as a standalone npm package.
// Provides minimal implementations of the components used by source files
// tested in this project. Individual tests may override these via jest.mock().
const React = require( 'react' );

module.exports = {
	Spinner: () => React.createElement( 'span', { className: 'components-spinner' } ),
	Button: React.forwardRef( function Button(
		{ children, onClick, disabled, type, style, className, 'aria-describedby': describedBy },
		ref
	) {
		return React.createElement(
			'button',
			{ ref, onClick, disabled, type, style, className, 'aria-describedby': describedBy },
			children
		);
	} ),
	// Closes on Escape and its button only, and leaves an Escape that was already handled, as the real modal does.
	Modal: ( { title, children, className, onRequestClose } ) =>
		React.createElement(
			'div',
			{
				role: 'dialog',
				'aria-label': title,
				className,
				onKeyDown: ( event ) => {
					if ( 'Escape' === event.key && ! event.defaultPrevented ) {
						event.preventDefault();
						onRequestClose();
					}
				},
			},
			React.createElement( 'h1', null, title ),
			React.createElement( 'button', { type: 'button', 'aria-label': 'Close', onClick: onRequestClose } ),
			children
		),
	SelectControl: ( { label, help, value, onChange, options = [], disabled, 'aria-describedby': describedBy } ) =>
		React.createElement(
			'select',
			{
				'aria-label': label,
				'aria-description': typeof help === 'string' ? help : undefined,
				'aria-describedby': describedBy,
				value,
				onChange: ( e ) => onChange( e.target.value ),
				disabled,
			},
			options.map( ( o ) =>
				React.createElement( 'option', { key: o.value, value: o.value }, o.label )
			)
		),
	TextControl: ( { label, value, onChange, type, placeholder, disabled, help } ) => {
		const input = React.createElement( 'input', {
			'aria-label': label,
			value,
			onChange: ( e ) => onChange( e.target.value ),
			type: type ?? 'text',
			placeholder,
			disabled,
		} );
		// Plain-string help only, so tests can assert it; nothing extra renders without it.
		return typeof help === 'string'
			? React.createElement( React.Fragment, null, input, React.createElement( 'p', null, help ) )
			: input;
	},
	// Shows the named initial tab (the first by default), and the tab that was clicked after that, as the real panel does.
	TabPanel: ( { children, tabs, className, initialTabName } ) => {
		const [ active, setActive ] = React.useState( initialTabName ?? tabs[ 0 ].name );
		const current = tabs.find( ( tab ) => tab.name === active ) ?? tabs[ 0 ];
		return React.createElement(
			'div',
			{ className },
			tabs.map( ( tab ) =>
				React.createElement(
					'button',
					{
						key: tab.name,
						role: 'tab',
						'aria-selected': tab.name === current.name,
						onClick: () => setActive( tab.name ),
					},
					tab.title
				)
			),
			children( current )
		);
	},
	Notice: ( { children, status, isDismissible, onRemove } ) =>
		React.createElement( 'div', { role: 'alert', 'data-status': status }, children ),
	ToggleControl: ( { label, help, checked, onChange, disabled } ) =>
		React.createElement( 'input', {
			type: 'checkbox',
			'aria-label': label,
			// Plain-string help only, so tests can assert disclosure text.
			'aria-description': typeof help === 'string' ? help : undefined,
			checked: !! checked,
			onChange: ( e ) => onChange( e.target.checked ),
			disabled,
		} ),
	CheckboxControl: ( { label, checked, onChange, disabled } ) =>
		React.createElement( 'input', {
			type: 'checkbox',
			'aria-label': label,
			checked: !! checked,
			onChange: ( e ) => onChange( e.target.checked ),
			disabled,
		} ),
};
