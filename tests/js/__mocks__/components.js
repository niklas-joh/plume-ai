// Stub for @wordpress/components — not installed as a standalone npm package.
// Provides minimal implementations of the components used by source files
// tested in this project. Individual tests may override these via jest.mock().
const React = require( 'react' );

module.exports = {
	// A named group of radios, each with its description, as the real control draws them.
	RadioControl: ( {
		label,
		options = [],
		selected,
		onChange,
		help,
		disabled,
		className,
		'aria-describedby': describedBy,
	} ) =>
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
							'aria-describedby': describedBy,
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
	ExternalLink: ( { children, href } ) =>
		React.createElement( 'a', { href, target: '_blank', rel: 'external noreferrer noopener' }, children ),
	// `label` names the button, as it does in the real component, `href` makes it
	// a link, and `accessibleWhenDisabled` keeps a disabled button focusable.
	// Forwards its ref, as the real component does.
	Button: React.forwardRef( function Button( { children, onClick, onAuxClick, disabled, accessibleWhenDisabled, isBusy, isPressed, variant, type, style, className, label, href, target, rel, ...rest }, ref ) {
		const unusable = disabled && accessibleWhenDisabled;
		return React.createElement(
			href ? 'a' : 'button',
			{
				ref,
				onClick: unusable ? undefined : onClick,
				onAuxClick,
				...( href
					? { href, target, rel }
					: { type, disabled: disabled && ! accessibleWhenDisabled } ),
				style,
				className,
				'aria-label': label,
				'aria-pressed': isPressed,
				'aria-disabled': unusable ? true : undefined,
				'data-variant': variant,
				'data-busy': isBusy ? 'true' : undefined,
				...Object.fromEntries( Object.entries( rest ).filter( ( [ key ] ) => key.startsWith( 'aria-' ) ) ),
			},
			children
		);
	} ),
	ExternalLink: ( { href, children } ) =>
		React.createElement( 'a', { href, target: '_blank' }, children ),
	SearchControl: ( { label, placeholder, value, onChange } ) =>
		React.createElement( 'input', {
			type: 'search',
			'aria-label': label,
			placeholder,
			value,
			onChange: ( e ) => onChange( e.target.value ),
		} ),
	// A labelled textarea whose help is its description, as the real control draws it.
	TextareaControl: React.forwardRef( function TextareaControl( { label, help, value, onChange, rows, className, __nextHasNoMarginBottom, ...rest }, ref ) {
		const id = React.useId();
		return React.createElement(
			'div',
			{ className },
			React.createElement( 'label', { htmlFor: id }, label ),
			React.createElement( 'textarea', {
				id,
				ref,
				rows,
				value,
				onChange: ( e ) => onChange( e.target.value ),
				'aria-describedby': help ? `${ id }-help` : undefined,
				...rest,
			} ),
			help && React.createElement( 'p', { id: `${ id }-help` }, help )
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
	MenuItem: ( { children, onClick, className, href } ) =>
		React.createElement( href ? 'a' : 'button', { role: 'menuitem', onClick, className, href }, children ),
	MenuGroup: ( { children } ) => React.createElement( 'div', null, children ),
	// A named button that shows its menu, which the menu's items can close.
	DropdownMenu: ( { label, toggleProps = {}, children } ) => {
		const [ isOpen, setIsOpen ] = React.useState( false );
		return React.createElement(
			React.Fragment,
			null,
			React.createElement( 'button', {
				type: 'button',
				'aria-label': label,
				'aria-expanded': isOpen,
				'aria-disabled': toggleProps.disabled ? true : undefined,
				onClick: toggleProps.disabled ? undefined : () => setIsOpen( ! isOpen ),
			} ),
			isOpen && React.createElement( 'div', { role: 'menu' }, children( { onClose: () => setIsOpen( false ) } ) )
		);
	},
	DateTimePicker: ( { currentDate, onChange } ) =>
		React.createElement( 'input', {
			'aria-label': 'Date and time',
			value: currentDate,
			onChange: ( e ) => onChange( e.target.value ),
		} ),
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
	TextControl: ( { label, value, onChange, type, placeholder, disabled, help, maxLength, dir } ) => {
		const input = React.createElement( 'input', {
			'aria-label': label,
			maxLength,
			dir,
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
	TabPanel: ( { children, tabs, className, initialTabName, onSelect } ) => {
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
						onClick: () => {
							setActive( tab.name );
							onSelect?.( tab.name );
						},
					},
					tab.title
				)
			),
			children( current )
		);
	},
	Notice: ( { children, status, actions = [], onRemove } ) =>
		React.createElement(
			'div',
			{ role: 'alert', 'data-status': status },
			children,
			actions.map( ( action ) =>
				React.createElement(
					'button',
					{ key: action.label, type: 'button', onClick: action.onClick },
					action.label
				)
			),
			onRemove && React.createElement( 'button', { type: 'button', 'aria-label': 'Close', onClick: onRemove } )
		),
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
	// A label that is more than text wraps the box, so the box keeps its name.
	CheckboxControl: ( { label, checked, onChange, disabled, 'aria-describedby': describedBy } ) => {
		const input = React.createElement( 'input', {
			type: 'checkbox',
			'aria-label': typeof label === 'string' ? label : undefined,
			'aria-describedby': describedBy,
			checked: !! checked,
			onChange: ( e ) => onChange( e.target.checked ),
			disabled,
		} );
		return typeof label === 'object'
			? React.createElement( 'label', null, input, label )
			: input;
	},
};
