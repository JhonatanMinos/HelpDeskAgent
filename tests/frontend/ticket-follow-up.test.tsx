import { expect, test } from 'bun:test';

function runScenario(scenario: string) {
	const script = `
		import { mock, expect } from 'bun:test';
		import { createElement } from 'react';
		import { renderToStaticMarkup } from 'react-dom/server';
		const requests = [], resets = [];
		const form = {data: {body: ''}, errors: {}, processing: false,
			setData(key, value) {this.data = {...this.data, [key]: value};},
			post(url, options) {requests.push({url, options, data: {...this.data}});},
			reset(key) {resets.push(key); this.data = {...this.data, [key]: ''};}};
		mock.module('@inertiajs/react', () => ({useForm: () => form}));
		const {TicketFollowUp} = await import('./resources/js/components/tickets/ticket-follow-up.tsx');
		const props = {teamSlug: 'local-team', ticketId: 7, comments: []};
		function nodes(node) {
			if (!node || typeof node !== 'object') return [];
			if (Array.isArray(node)) return node.flatMap(nodes);
			return [node, ...nodes(node.props?.children)];
		}
		function render() {return nodes(TicketFollowUp(props));}
		${scenario}
	`;
	const result = Bun.spawnSync(['bun', '--eval', script], { cwd: process.cwd() });
	expect(result.exitCode, result.stderr.toString()).toBe(0);
}

test('follow-up submits the entered body to the team route and resets only on success', () => {
	runScenario(`
		let prevented = false;
		render().find(node => node.props?.id === 'ticket-comment').props.onChange({target: {value: 'Customer update'}});
		render().find(node => node.type === 'form').props.onSubmit({preventDefault() {prevented = true;}});
		expect(prevented).toBe(true);
		expect(requests[0]).toMatchObject({url: '/local-team/tickets/7/comments', data: {body: 'Customer update'}, options: {preserveScroll: true}});
		expect(resets).toEqual([]);
		form.errors = {body: 'El comentario es obligatorio.'};
		expect(render().some(node => node.props?.children === 'El comentario es obligatorio.')).toBe(true);
		expect(form.data.body).toBe('Customer update');
		form.processing = true;
		expect(render().find(node => node.props?.type === 'submit').props.disabled).toBe(true);
		requests[0].options.onSuccess();
		expect(resets).toEqual(['body']);
		expect(form.data.body).toBe('');
	`);
});

test('follow-up SSR preserves accessible empty and populated states', () => {
	runScenario(`
		const empty = renderToStaticMarkup(createElement(TicketFollowUp, props));
		expect(empty).toContain('for="ticket-comment"');
		expect(empty).toContain('id="ticket-comment"');
		expect(empty).toContain('Aún no hay seguimientos.');
		props.comments = [{id: 1, body: 'First line\\nSecond line', created_at: '2026-10-29T12:00:00Z', user: {id: 2, name: 'Ana'}}];
		const populated = renderToStaticMarkup(createElement(TicketFollowUp, props));
		expect(populated).toContain('Ana');
		expect(populated).toContain('First line\\nSecond line');
		expect(populated).toContain(new Date(props.comments[0].created_at).toLocaleString('es-MX'));
		expect(populated).not.toContain('Aún no hay seguimientos.');
	`);
});
