// Stands in for the `cloudflare:workers` module, which only exists inside the
// Workers runtime. Vitest runs in plain Node, so vitest.config.ts aliases the
// import to this file. Only what `UsageCounter` needs is modelled.
export class DurableObject< Env = unknown > {
	ctx: unknown;
	env: Env;
	constructor( ctx: unknown, env: Env ) {
		this.ctx = ctx;
		this.env = env;
	}
}
