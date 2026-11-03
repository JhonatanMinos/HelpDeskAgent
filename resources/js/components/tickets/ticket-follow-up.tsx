import { useForm } from '@inertiajs/react';
import { MessageSquareText } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import commentsRoute from '@/routes/tickets/comments';

export interface TicketComment {
	id: number;
	body: string;
	created_at: string;
	user: { id: number; name: string };
}

interface TicketFollowUpProps {
	teamSlug: string;
	ticketId: number;
	comments: TicketComment[];
}

export function TicketFollowUp({ teamSlug, ticketId, comments }: TicketFollowUpProps) {
	const commentForm = useForm({ body: '' });

	const submitComment = (event: React.FormEvent) => {
		event.preventDefault();

		commentForm.post(commentsRoute.store({ current_team: teamSlug, ticket: ticketId }).url, {
			preserveScroll: true,
			onSuccess: () => commentForm.reset('body'),
		});
	};

	return (
		<div className="min-w-0 rounded-2xl border bg-card p-5 shadow-sm md:p-6">
			<div className="mb-4 flex items-center gap-2">
				<MessageSquareText className="size-4" />
				<h2 className="font-semibold">Seguimiento</h2>
			</div>

			<form onSubmit={submitComment} className="space-y-3">
				<label htmlFor="ticket-comment" className="text-sm font-medium">
					Nuevo seguimiento
				</label>
				<Textarea
					id="ticket-comment"
					value={commentForm.data.body}
					onChange={(event) => commentForm.setData('body', event.target.value)}
					rows={4}
					placeholder="Escribe una actualización o respuesta para el cliente..."
				/>
				{commentForm.errors.body && (
					<p className="text-xs text-destructive">{commentForm.errors.body}</p>
				)}
				<Button type="submit" disabled={commentForm.processing}>
					Agregar seguimiento
				</Button>
			</form>

			<div className="mt-6 space-y-3">
				{comments.length === 0 ? (
					<div className="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">
						Aún no hay seguimientos. Añade el primer comentario para registrar el avance.
					</div>
				) : (
					comments.map((comment) => (
						<div key={comment.id} className="rounded-lg border p-3">
							<div className="mb-2 flex items-center justify-between text-sm">
								<span className="font-medium">{comment.user.name}</span>
								<span className="text-muted-foreground">
									{new Date(comment.created_at).toLocaleString('es-MX')}
								</span>
							</div>
							<p className="text-sm leading-6 whitespace-pre-wrap">{comment.body}</p>
						</div>
					))
				)}
			</div>
		</div>
	);
}
