// Stub for @wordpress/components — not installed as a standalone npm package.
// Provides minimal implementations of the components used by source files
// tested in this project. Individual tests may override these via jest.mock().
const React = require( 'react' );

module.exports = {
	Spinner: () => React.createElement( 'span', { className: 'components-spinner' } ),
	Button: ( { children, onClick, disabled, type, variant, isBusy, style, className } ) =>
		React.createElement( 'button', { onClick, disabled, type, style, className }, children ),
	SelectControl: ( { label, value, onChange, options = [], disabled } ) =>
		React.createElement(
			'select',
			{ 'aria-label': label, value, onChange: ( e ) => onChange( e.target.value ), disabled },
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
	TabPanel: ( { children, tabs, className } ) =>
		React.createElement(
			'div',
			{ className },
			tabs.map( ( tab ) =>
				React.createElement(
					'button',
					{ key: tab.name, role: 'tab' },
					tab.title
				)
			),
			children( tabs[ 0 ] )
		),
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
