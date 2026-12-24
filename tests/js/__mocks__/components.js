// Stub for @wordpress/components — not installed as a standalone npm package.
// Provides minimal implementations of the components used by source files
// tested in this project. Individual tests may override these via jest.mock().
const React = require( 'react' );

module.exports = {
	// A named group of radios, each with its description, as the real control draws them.
	RadioControl: ( { label, options = [], selected, onChange, help, disabled, className } ) =>
		React.createElement(
			'fieldset',
			{ className },
			React.createElement( 'legend', null, label ),
			options.map( ( o ) =>
				React.createElement(
					'div',
					{ key: o.value },
					React.createElement(
						'label',
						null,
						React.createElement( 'input', {
							type: 'radio',
							value: o.value,
							checked: o.value === selected,
							disabled,
							onChange: () => onChange( o.value ),
						} ),
						o.label
					),
					o.description && React.createElement( 'p', null, o.description )
				)
			),
			help && React.createElement( 'p', null, help )
		),
	Spinner: () => React.createElement( 'span', { className: 'components-spinner' } ),
	// `label` names an icon button, as it does in the real component.
	// Forwards its ref, as the real component does.
	Button: React.forwardRef( function Button( { children, onClick, disabled, type, style, className, label, ...rest }, ref ) {
		return React.createElement(
			'button',
			{
				ref,
				onClick,
				disabled,
				type,
				style,
				className,
				'aria-label': label,
				...Object.fromEntries( Object.entries( rest ).filter( ( [ key ] ) => key.startsWith( 'aria-' ) ) ),
			},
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
	NavigableMenu: ( { children, className, 'aria-label': label } ) =>
		React.createElement( 'div', { role: 'menu', className, 'aria-label': label }, children ),
	MenuItem: ( { children, onClick, className } ) =>
		React.createElement( 'button', { role: 'menuitem', onClick, className }, children ),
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
