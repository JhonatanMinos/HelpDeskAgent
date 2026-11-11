import type { PageProps as InertiaPageProps } from '@inertiajs/core';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, AtSign, Mail, Package, Pencil, Trash2, User, Users } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useCurrentTeam } from '@/hooks/use-current-team';
import {
	destroy as destroyAsset,
	index as inventoryIndex,
	show as showAsset,
	update as updateAsset,
} from '@/routes/inventory';
import {
	destroy as destroyEmailAccount,
	store as storeEmailAccount,
	update as updateEmailAccount,
} from '@/routes/inventory/email-accounts';
import {
	destroy as destroyEmployee,
	store as storeEmployee,
	update as updateEmployee,
} from '@/routes/inventory/employees';

type AssetType = 'laptop' | 'desktop' | 'server' | 'monitor' | 'printer' | 'other';
type AssetStatus = 'available' | 'assigned' | 'maintenance' | 'retired';
type EmailAccountType = 'corporate' | 'alias' | 'shared';
type EmailAccountStatus = 'active' | 'suspended' | 'retired';

interface AssetDetail {
	id: number;
	type: AssetType;
	status: AssetStatus;
	brand: string | null;
	model: string | null;
	serial_number: string | null;
	purchased_at: string | null;
	notes: string | null;
	store: { id: number; name: string } | null;
	created_at: string;
	updated_at: string;
}

interface Assignee {
	id: number;
	name: string;
	job_title: string | null;
	email: string | null;
}

interface EmployeeSummary {
	id: number;
	name: string;
}

interface EmailAccountSummary {
	id: number;
	address: string;
	type: EmailAccountType;
	status: EmailAccountStatus;
	employee_id: number | null;
	notes: string | null;
}

interface PageProps extends InertiaPageProps {
	asset: AssetDetail;
	assignee: Assignee | null;
	stores: Array<{ id: number; name: string }>;
	employees: EmployeeSummary[];
	emailAccounts?: EmailAccountSummary[];
}

const STATUS_LABEL: Record<AssetStatus, string> = {
	available: 'Disponible',
	assigned: 'Asignado',
	maintenance: 'En mantenimiento',
	retired: 'De baja',
};

const STATUS_CLASS: Record<AssetStatus, string> = {
	available: 'bg-emerald-500/15 text-emerald-500',
	assigned: 'bg-blue-500/15 text-blue-500',
	maintenance: 'bg-amber-500/15 text-amber-500',
	retired: 'bg-slate-500/15 text-slate-500',
};

const TYPE_LABEL: Record<AssetType, string> = {
	laptop: 'Laptop',
	desktop: 'Equipo de escritorio',
	server: 'Servidor',
	monitor: 'Monitor',
	printer: 'Impresora',
	other: 'Otro',
};

const EMAIL_TYPE_LABEL: Record<EmailAccountType, string> = {
	corporate: 'Corporativa',
	alias: 'Alias',
	shared: 'Compartida',
};

const EMAIL_STATUS_LABEL: Record<EmailAccountStatus, string> = {
	active: 'Activa',
	suspended: 'Suspendida',
	retired: 'Retirada',
};

const EMAIL_STATUS_CLASS: Record<EmailAccountStatus, string> = {
	active: 'bg-emerald-500/15 text-emerald-500',
	suspended: 'bg-amber-500/15 text-amber-500',
	retired: 'bg-slate-500/15 text-slate-500',
};

const SELECT_CLASS =
	'mt-1 min-h-10 w-full rounded-lg border border-input bg-background px-3 py-2 text-sm outline-none transition focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30';

function ConfirmDelete({
	open,
	title,
	description,
	processing,
	onCancel,
	onConfirm,
}: {
	open: boolean;
	title: string;
	description: string;
	processing: boolean;
	onCancel: () => void;
	onConfirm: () => void;
}) {
	return (
		<Dialog open={open} onOpenChange={(next) => !next && !processing && onCancel()}>
			<DialogContent className="sm:max-w-md">
				<DialogHeader>
					<DialogTitle>{title}</DialogTitle>
					<DialogDescription>{description}</DialogDescription>
				</DialogHeader>
				<DialogFooter>
					<Button type="button" variant="outline" disabled={processing} onClick={onCancel}>
						Cancelar
					</Button>
					<Button type="button" variant="destructive" disabled={processing} onClick={onConfirm}>
						Eliminar
					</Button>
				</DialogFooter>
			</DialogContent>
		</Dialog>
	);
}

function AssetForm({
	asset,
	assignee,
	stores,
	employees,
	teamSlug,
}: {
	asset: AssetDetail;
	assignee: Assignee | null;
	stores: Array<{ id: number; name: string }>;
	employees: EmployeeSummary[];
	teamSlug: string;
}) {
	const form = useForm({
		type: asset.type,
		status: asset.status,
		brand: asset.brand ?? '',
		model: asset.model ?? '',
		serial_number: asset.serial_number ?? '',
		store_id: asset.store?.id?.toString() ?? '',
		assigned_employee_id: assignee?.id?.toString() ?? '',
		purchased_at: asset.purchased_at ?? '',
		notes: asset.notes ?? '',
	});
	const { data, setData, patch, processing, errors } = form;
	const [confirmingDelete, setConfirmingDelete] = useState(false);

	useEffect(() => {
		form.transform((values) => ({
			type: values.type,
			status: values.status,
			brand: values.brand || null,
			model: values.model || null,
			serial_number: values.serial_number || null,
			store_id: values.store_id || null,
			assigned_employee_id: values.assigned_employee_id || null,
			purchased_at: values.purchased_at || null,
			notes: values.notes || null,
		}));
	}, [form]);

	const submit = (event: React.FormEvent) => {
		event.preventDefault();

		patch(updateAsset({ current_team: teamSlug, computerAsset: asset.id }).url, {
			preserveScroll: true,
		});
	};

	const changeStatus = (status: AssetStatus) => {
		setData('status', status);

		// El backend solo admite responsable en el estado 'assigned': al salir
		// de ese estado la vista libera el campo para no enviar un dato imposible.
		if (status !== 'assigned') {
			setData('assigned_employee_id', '');
		}
	};

	const remove = () => {
		router.delete(destroyAsset({ current_team: teamSlug, computerAsset: asset.id }).url, {
			preserveScroll: true,
			onFinish: () => setConfirmingDelete(false),
		});
	};

	return (
		<Card className="shadow-none">
			<CardHeader className="pb-2">
				<CardTitle className="flex items-center gap-2 text-sm font-medium">
					<Pencil className="size-4 text-primary" />
					Actualizar equipo
				</CardTitle>
			</CardHeader>
			<CardContent className="space-y-4">
				<form onSubmit={submit} className="space-y-4">
					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-update-type" className="text-sm font-medium">
								Tipo de equipo
							</label>
							<select
								id="inventory-update-type"
								className={SELECT_CLASS}
								value={data.type}
								onChange={(event) => setData('type', event.target.value as AssetType)}
							>
								{Object.entries(TYPE_LABEL).map(([value, label]) => (
									<option key={value} value={value}>
										{label}
									</option>
								))}
							</select>
							{errors.type && <p className="mt-1 text-xs text-destructive">{errors.type}</p>}
						</div>

						<div>
							<label htmlFor="inventory-update-status" className="text-sm font-medium">
								Estado
							</label>
							<select
								id="inventory-update-status"
								className={SELECT_CLASS}
								value={data.status}
								onChange={(event) => changeStatus(event.target.value as AssetStatus)}
							>
								{Object.entries(STATUS_LABEL).map(([value, label]) => (
									<option key={value} value={value}>
										{label}
									</option>
								))}
							</select>
							{errors.status && <p className="mt-1 text-xs text-destructive">{errors.status}</p>}
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-update-brand" className="text-sm font-medium">
								Marca
							</label>
							<Input
								id="inventory-update-brand"
								value={data.brand}
								onChange={(event) => setData('brand', event.target.value)}
								className="mt-1"
							/>
							{errors.brand && <p className="mt-1 text-xs text-destructive">{errors.brand}</p>}
						</div>

						<div>
							<label htmlFor="inventory-update-model" className="text-sm font-medium">
								Modelo
							</label>
							<Input
								id="inventory-update-model"
								value={data.model}
								onChange={(event) => setData('model', event.target.value)}
								className="mt-1"
							/>
							{errors.model && <p className="mt-1 text-xs text-destructive">{errors.model}</p>}
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-update-serial_number" className="text-sm font-medium">
								Número de serie
							</label>
							<Input
								id="inventory-update-serial_number"
								value={data.serial_number}
								onChange={(event) => setData('serial_number', event.target.value)}
								className="mt-1"
							/>
							{errors.serial_number && (
								<p className="mt-1 text-xs text-destructive">{errors.serial_number}</p>
							)}
						</div>

						<div>
							<label htmlFor="inventory-update-purchased_at" className="text-sm font-medium">
								Fecha de compra
							</label>
							<Input
								id="inventory-update-purchased_at"
								type="date"
								value={data.purchased_at}
								onChange={(event) => setData('purchased_at', event.target.value)}
								className="mt-1"
							/>
							{errors.purchased_at && (
								<p className="mt-1 text-xs text-destructive">{errors.purchased_at}</p>
							)}
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-update-store_id" className="text-sm font-medium">
								Sucursal
							</label>
							<select
								id="inventory-update-store_id"
								className={SELECT_CLASS}
								value={data.store_id}
								onChange={(event) => setData('store_id', event.target.value)}
							>
								<option value="">Sin sucursal</option>
								{stores.map((store) => (
									<option key={store.id} value={store.id}>
										{store.name}
									</option>
								))}
							</select>
							{errors.store_id && (
								<p className="mt-1 text-xs text-destructive">{errors.store_id}</p>
							)}
						</div>

						<div>
							<label
								htmlFor="inventory-update-assigned_employee_id"
								className="text-sm font-medium"
							>
								Responsable
							</label>
							<select
								id="inventory-update-assigned_employee_id"
								className={SELECT_CLASS}
								value={data.assigned_employee_id}
								disabled={data.status !== 'assigned'}
								onChange={(event) => setData('assigned_employee_id', event.target.value)}
							>
								<option value="">Sin responsable</option>
								{employees.map((employee) => (
									<option key={employee.id} value={employee.id}>
										{employee.name}
									</option>
								))}
							</select>
							{errors.assigned_employee_id && (
								<p className="mt-1 text-xs text-destructive">{errors.assigned_employee_id}</p>
							)}
							<p className="mt-1 text-xs text-muted-foreground">
								{data.status === 'assigned'
									? 'Un equipo asignado necesita un responsable.'
									: 'Solo un equipo asignado puede tener responsable.'}
							</p>
						</div>
					</div>

					<div>
						<label htmlFor="inventory-update-notes" className="text-sm font-medium">
							Notas
						</label>
						<Textarea
							id="inventory-update-notes"
							rows={3}
							value={data.notes}
							onChange={(event) => setData('notes', event.target.value)}
							className="mt-1"
						/>
						{errors.notes && <p className="mt-1 text-xs text-destructive">{errors.notes}</p>}
					</div>

					<div className="flex flex-wrap items-center gap-2">
						<Button type="submit" disabled={processing}>
							Guardar cambios
						</Button>
						<Button
							type="button"
							variant="outline"
							disabled={processing}
							onClick={() => setConfirmingDelete(true)}
						>
							<Trash2 />
							Eliminar equipo
						</Button>
					</div>
				</form>

				<ConfirmDelete
					open={confirmingDelete}
					title="Eliminar equipo"
					description="Se eliminará el equipo del inventario. Los equipos y las cuentas de correo que lo referencian conservarán su registro. Esta acción no se puede deshacer."
					processing={processing}
					onCancel={() => setConfirmingDelete(false)}
					onConfirm={remove}
				/>
			</CardContent>
		</Card>
	);
}

function EmployeeManager({
	teamSlug,
	employees,
	stores,
}: {
	teamSlug: string;
	employees: EmployeeSummary[];
	stores: Array<{ id: number; name: string }>;
}) {
	const form = useForm({
		name: '',
		job_title: '',
		email: '',
		store_id: '',
		notes: '',
	});
	const { data, setData, post, patch, processing, errors, reset } = form;
	const [editingId, setEditingId] = useState<number | null>(null);
	const [deletingId, setDeletingId] = useState<number | null>(null);

	// La vista solo conoce el nombre de cada persona: los campos vacíos se
	// omiten del envío para no borrar el puesto o el correo que ya tiene.
	useEffect(() => {
		form.transform((values) =>
			Object.fromEntries(Object.entries(values).filter(([, value]) => value !== ''))
		);
	}, [form]);

	const startEditing = (employee: EmployeeSummary) => {
		form.clearErrors();
		form.setData({
			name: employee.name,
			job_title: '',
			email: '',
			store_id: '',
			notes: '',
		});
		setEditingId(employee.id);
	};

	const cancelEditing = () => {
		setEditingId(null);
		form.reset();
		form.clearErrors();
	};

	const submit = (event: React.FormEvent) => {
		event.preventDefault();

		if (editingId === null) {
			post(storeEmployee({ current_team: teamSlug }).url, {
				preserveScroll: true,
				onSuccess: () => reset(),
			});

			return;
		}

		patch(updateEmployee({ current_team: teamSlug, employee: editingId }).url, {
			preserveScroll: true,
			onSuccess: () => cancelEditing(),
		});
	};

	const remove = () => {
		if (deletingId === null) {
			return;
		}

		router.delete(destroyEmployee({ current_team: teamSlug, employee: deletingId }).url, {
			preserveScroll: true,
			onFinish: () => setDeletingId(null),
		});
	};

	return (
		<Card className="shadow-none">
			<CardHeader className="pb-2">
				<CardTitle className="flex items-center gap-2 text-sm font-medium">
					<Users className="size-4 text-primary" />
					Personas del inventario
				</CardTitle>
			</CardHeader>
			<CardContent className="space-y-4">
				<form onSubmit={submit} className="space-y-3">
					<p className="text-sm font-medium">
						{editingId === null ? 'Registrar persona' : 'Editar persona'}
					</p>

					<div className="grid gap-3 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-employee-name" className="text-sm font-medium">
								Nombre
							</label>
							<Input
								id="inventory-employee-name"
								required
								value={data.name}
								onChange={(event) => setData('name', event.target.value)}
								className="mt-1"
								placeholder="Ej. Ana Pérez"
							/>
							{errors.name && <p className="mt-1 text-xs text-destructive">{errors.name}</p>}
						</div>

						<div>
							<label htmlFor="inventory-employee-job_title" className="text-sm font-medium">
								Puesto
							</label>
							<Input
								id="inventory-employee-job_title"
								value={data.job_title}
								onChange={(event) => setData('job_title', event.target.value)}
								className="mt-1"
								placeholder="Ej. Cajera"
							/>
							{errors.job_title && (
								<p className="mt-1 text-xs text-destructive">{errors.job_title}</p>
							)}
						</div>
					</div>

					<div className="grid gap-3 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-employee-email" className="text-sm font-medium">
								Correo
							</label>
							<Input
								id="inventory-employee-email"
								type="email"
								value={data.email}
								onChange={(event) => setData('email', event.target.value)}
								className="mt-1"
								placeholder="ana@empresa.com"
							/>
							{errors.email && <p className="mt-1 text-xs text-destructive">{errors.email}</p>}
						</div>

						<div>
							<label htmlFor="inventory-employee-store_id" className="text-sm font-medium">
								Sucursal
							</label>
							<select
								id="inventory-employee-store_id"
								className={SELECT_CLASS}
								value={data.store_id}
								onChange={(event) => setData('store_id', event.target.value)}
							>
								<option value="">Sin sucursal</option>
								{stores.map((store) => (
									<option key={store.id} value={store.id}>
										{store.name}
									</option>
								))}
							</select>
							{errors.store_id && (
								<p className="mt-1 text-xs text-destructive">{errors.store_id}</p>
							)}
						</div>
					</div>

					<p className="text-xs text-muted-foreground">
						Los campos que dejes vacíos no se envían: el resto del registro se conserva.
					</p>

					<div className="flex flex-wrap items-center gap-2">
						<Button type="submit" disabled={processing}>
							{editingId === null ? 'Registrar persona' : 'Guardar cambios'}
						</Button>
						{editingId !== null && (
							<Button type="button" variant="outline" disabled={processing} onClick={cancelEditing}>
								Cancelar
							</Button>
						)}
					</div>
				</form>

				<div className="divide-y rounded-lg border">
					{employees.length === 0 ? (
						<p className="p-4 text-sm text-muted-foreground">
							Todavía no hay personas registradas en el inventario.
						</p>
					) : (
						employees.map((employee) => (
							<div
								key={employee.id}
								className="flex flex-wrap items-center justify-between gap-2 p-3"
							>
								<div className="flex items-center gap-2">
									<User className="size-4 text-muted-foreground" />
									<span className="text-sm font-medium">{employee.name}</span>
								</div>
								<div className="flex items-center gap-1">
									<Button
										type="button"
										variant="ghost"
										size="sm"
										aria-label={`Editar ${employee.name}`}
										onClick={() => startEditing(employee)}
									>
										<Pencil />
										Editar
									</Button>
									<Button
										type="button"
										variant="ghost"
										size="sm"
										className="text-destructive hover:text-destructive"
										aria-label={`Eliminar ${employee.name}`}
										onClick={() => setDeletingId(employee.id)}
									>
										<Trash2 />
										Eliminar
									</Button>
								</div>
							</div>
						))
					)}
				</div>

				<ConfirmDelete
					open={deletingId !== null}
					title="Eliminar persona"
					description="Se eliminará la persona del inventario. Los equipos y las cuentas de correo que tenía asignados quedan sin responsable, pero no se borran. Esta acción no se puede deshacer."
					processing={processing}
					onCancel={() => setDeletingId(null)}
					onConfirm={remove}
				/>
			</CardContent>
		</Card>
	);
}

function EmailAccountManager({
	teamSlug,
	employees,
	accounts,
}: {
	teamSlug: string;
	employees: EmployeeSummary[];
	accounts?: EmailAccountSummary[];
}) {
	const form = useForm({
		address: '',
		type: 'corporate' as EmailAccountType,
		status: 'active' as EmailAccountStatus,
		employee_id: '',
		notes: '',
	});
	const { data, setData, post, patch, processing, errors, reset } = form;
	const [editingId, setEditingId] = useState<number | null>(null);
	const [deletingId, setDeletingId] = useState<number | null>(null);

	useEffect(() => {
		form.transform((values) => ({
			address: values.address,
			type: values.type,
			status: values.status,
			employee_id: values.employee_id || null,
			notes: values.notes || null,
		}));
	}, [form]);

	const startEditing = (account: EmailAccountSummary) => {
		form.clearErrors();
		form.setData({
			address: account.address,
			type: account.type,
			status: account.status,
			employee_id: account.employee_id?.toString() ?? '',
			notes: account.notes ?? '',
		});
		setEditingId(account.id);
	};

	const cancelEditing = () => {
		setEditingId(null);
		form.reset();
		form.clearErrors();
	};

	const submit = (event: React.FormEvent) => {
		event.preventDefault();

		if (editingId === null) {
			post(storeEmailAccount({ current_team: teamSlug }).url, {
				preserveScroll: true,
				onSuccess: () => reset(),
			});

			return;
		}

		patch(updateEmailAccount({ current_team: teamSlug, emailAccount: editingId }).url, {
			preserveScroll: true,
			onSuccess: () => cancelEditing(),
		});
	};

	const remove = () => {
		if (deletingId === null) {
			return;
		}

		router.delete(destroyEmailAccount({ current_team: teamSlug, emailAccount: deletingId }).url, {
			preserveScroll: true,
			onFinish: () => setDeletingId(null),
		});
	};

	const ownerRequired = data.type !== 'shared';
	const employeeName = (employeeId: number | null) =>
		employees.find((employee) => employee.id === employeeId)?.name ?? 'Sin responsable';

	return (
		<Card className="shadow-none">
			<CardHeader className="pb-2">
				<CardTitle className="flex items-center gap-2 text-sm font-medium">
					<AtSign className="size-4 text-primary" />
					Cuentas de correo
				</CardTitle>
			</CardHeader>
			<CardContent className="space-y-4">
				<form onSubmit={submit} className="space-y-3">
					<p className="text-sm font-medium">
						{editingId === null ? 'Registrar cuenta' : 'Editar cuenta'}
					</p>

					<div>
						<label htmlFor="inventory-email-address" className="text-sm font-medium">
							Dirección
						</label>
						<Input
							id="inventory-email-address"
							required
							type="email"
							value={data.address}
							onChange={(event) => setData('address', event.target.value)}
							className="mt-1"
							placeholder="nombre@empresa.com"
						/>
						{errors.address && <p className="mt-1 text-xs text-destructive">{errors.address}</p>}
					</div>

					<div className="grid gap-3 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-email-type" className="text-sm font-medium">
								Tipo
							</label>
							<select
								id="inventory-email-type"
								className={SELECT_CLASS}
								value={data.type}
								onChange={(event) => setData('type', event.target.value as EmailAccountType)}
							>
								{Object.entries(EMAIL_TYPE_LABEL).map(([value, label]) => (
									<option key={value} value={value}>
										{label}
									</option>
								))}
							</select>
							{errors.type && <p className="mt-1 text-xs text-destructive">{errors.type}</p>}
						</div>

						<div>
							<label htmlFor="inventory-email-status" className="text-sm font-medium">
								Estado
							</label>
							<select
								id="inventory-email-status"
								className={SELECT_CLASS}
								value={data.status}
								onChange={(event) => setData('status', event.target.value as EmailAccountStatus)}
							>
								{Object.entries(EMAIL_STATUS_LABEL).map(([value, label]) => (
									<option key={value} value={value}>
										{label}
									</option>
								))}
							</select>
							{errors.status && <p className="mt-1 text-xs text-destructive">{errors.status}</p>}
						</div>
					</div>

					<div>
						<label htmlFor="inventory-email-employee_id" className="text-sm font-medium">
							Responsable
						</label>
						<select
							id="inventory-email-employee_id"
							className={SELECT_CLASS}
							value={data.employee_id}
							onChange={(event) => setData('employee_id', event.target.value)}
						>
							<option value="">Sin responsable</option>
							{employees.map((employee) => (
								<option key={employee.id} value={employee.id}>
									{employee.name}
								</option>
							))}
						</select>
						{errors.employee_id && (
							<p className="mt-1 text-xs text-destructive">{errors.employee_id}</p>
						)}
						<p className="mt-1 text-xs text-muted-foreground">
							{ownerRequired
								? 'Una cuenta corporativa o un alias pertenece a una persona.'
								: 'Un buzón compartido puede no tener responsable.'}
						</p>
					</div>

					<div className="flex flex-wrap items-center gap-2">
						<Button type="submit" disabled={processing}>
							{editingId === null ? 'Registrar cuenta' : 'Guardar cambios'}
						</Button>
						{editingId !== null && (
							<Button type="button" variant="outline" disabled={processing} onClick={cancelEditing}>
								Cancelar
							</Button>
						)}
					</div>
				</form>

				{accounts && (
					<div className="divide-y rounded-lg border">
						{accounts.length === 0 ? (
							<p className="p-4 text-sm text-muted-foreground">
								Todavía no hay cuentas de correo registradas en el equipo.
							</p>
						) : (
							accounts.map((account) => (
								<div
									key={account.id}
									className="flex flex-wrap items-center justify-between gap-2 p-3"
								>
									<div className="min-w-0">
										<p className="truncate text-sm font-medium">{account.address}</p>
										<p className="text-xs text-muted-foreground">
											{EMAIL_TYPE_LABEL[account.type]} · {employeeName(account.employee_id)}
										</p>
									</div>
									<div className="flex items-center gap-1">
										<Badge
											variant="outline"
											className={EMAIL_STATUS_CLASS[account.status] ?? EMAIL_STATUS_CLASS.retired}
										>
											{EMAIL_STATUS_LABEL[account.status] ?? account.status}
										</Badge>
										<Button
											type="button"
											variant="ghost"
											size="sm"
											aria-label={`Editar ${account.address}`}
											onClick={() => startEditing(account)}
										>
											<Pencil />
											Editar
										</Button>
										<Button
											type="button"
											variant="ghost"
											size="sm"
											className="text-destructive hover:text-destructive"
											aria-label={`Eliminar ${account.address}`}
											onClick={() => setDeletingId(account.id)}
										>
											<Trash2 />
											Eliminar
										</Button>
									</div>
								</div>
							))
						)}
					</div>
				)}

				<ConfirmDelete
					open={deletingId !== null}
					title="Eliminar cuenta de correo"
					description="Se eliminará la cuenta de correo del inventario. Esta acción no se puede deshacer."
					processing={processing}
					onCancel={() => setDeletingId(null)}
					onConfirm={remove}
				/>
			</CardContent>
		</Card>
	);
}

export default function InventoryShow() {
	const currentTeam = useCurrentTeam();
	const { asset, assignee, stores, employees, emailAccounts } = usePage<PageProps>().props;

	const title = [asset.brand, asset.model].filter(Boolean).join(' ') || `Equipo #${asset.id}`;

	return (
		<>
			<Head title={title} />

			<div className="mx-auto flex w-full max-w-7xl flex-col gap-6 p-4 md:p-6">
				<div className="flex items-center gap-2">
					<Link
						href={inventoryIndex({ current_team: currentTeam.slug }).url}
						className="inline-flex items-center gap-2 text-sm text-muted-foreground hover:text-foreground"
					>
						<ArrowLeft className="size-4" />
						Volver al inventario
					</Link>
				</div>

				<header className="flex flex-wrap items-start justify-between gap-3">
					<div>
						<p className="mb-2 text-xs font-semibold uppercase tracking-widest text-primary">
							Inventario de equipos · #{asset.id}
						</p>
						<h1 className="text-2xl font-semibold tracking-tight md:text-3xl">{title}</h1>
						<p className="mt-2 text-sm text-muted-foreground">
							{TYPE_LABEL[asset.type] ?? asset.type} · Serie{' '}
							{asset.serial_number ?? 'sin registrar'}
						</p>
					</div>
					<Badge variant="outline" className={STATUS_CLASS[asset.status] ?? STATUS_CLASS.retired}>
						{STATUS_LABEL[asset.status] ?? asset.status}
					</Badge>
				</header>

				<div className="grid gap-6 xl:grid-cols-[1.05fr_0.95fr]">
					<div className="space-y-6">
						<Card className="shadow-none">
							<CardHeader className="pb-2">
								<CardTitle className="flex items-center gap-2 text-sm font-medium">
									<Package className="size-4 text-primary" />
									Datos del equipo
								</CardTitle>
							</CardHeader>
							<CardContent className="space-y-4">
								<dl className="grid gap-4 sm:grid-cols-2">
									<div>
										<dt className="text-xs text-muted-foreground">Marca y modelo</dt>
										<dd className="text-sm font-medium">
											{[asset.brand, asset.model].filter(Boolean).join(' ') || 'Sin descripción'}
										</dd>
									</div>
									<div>
										<dt className="text-xs text-muted-foreground">Número de serie</dt>
										<dd className="text-sm font-medium">
											{asset.serial_number ?? 'Sin registrar'}
										</dd>
									</div>
									<div>
										<dt className="text-xs text-muted-foreground">Tipo</dt>
										<dd className="text-sm font-medium">{TYPE_LABEL[asset.type] ?? asset.type}</dd>
									</div>
									<div>
										<dt className="text-xs text-muted-foreground">Fecha de compra</dt>
										<dd className="text-sm font-medium">{asset.purchased_at ?? 'Sin registrar'}</dd>
									</div>
									<div>
										<dt className="text-xs text-muted-foreground">Sucursal</dt>
										<dd className="text-sm font-medium">{asset.store?.name ?? 'Sin sucursal'}</dd>
									</div>
									<div>
										<dt className="text-xs text-muted-foreground">Registrado</dt>
										<dd className="text-sm font-medium">
											{new Date(asset.created_at).toLocaleString('es-MX')}
										</dd>
									</div>
								</dl>

								<div>
									<p className="text-xs text-muted-foreground">Notas</p>
									<p className="mt-1 rounded-lg border bg-muted/40 p-3 text-sm leading-6 whitespace-pre-wrap">
										{asset.notes || 'Sin notas'}
									</p>
								</div>
							</CardContent>
						</Card>

						<Card className="shadow-none">
							<CardHeader className="pb-2">
								<CardTitle className="flex items-center gap-2 text-sm font-medium">
									<User className="size-4 text-primary" />
									Responsable
								</CardTitle>
							</CardHeader>
							<CardContent>
								{assignee ? (
									<div className="space-y-1">
										<p className="text-sm font-medium">{assignee.name}</p>
										<p className="text-sm text-muted-foreground">
											{assignee.job_title ?? 'Sin puesto registrado'}
										</p>
										{assignee.email && (
											<p className="flex items-center gap-1 text-sm text-muted-foreground">
												<Mail className="size-3.5" />
												{assignee.email}
											</p>
										)}
									</div>
								) : (
									<div className="rounded-lg border border-dashed p-4 text-sm text-muted-foreground">
										<p className="font-medium text-foreground">Sin responsable asignado</p>
										<p className="mt-1">
											Este equipo está en la bodega: puedes asignarlo eligiendo el estado “Asignado”
											y eligiendo a la persona que lo tiene.
										</p>
									</div>
								)}
							</CardContent>
						</Card>
					</div>

					<div className="space-y-6">
						<AssetForm
							asset={asset}
							assignee={assignee}
							stores={stores}
							employees={employees}
							teamSlug={currentTeam.slug}
						/>
					</div>
				</div>

				<div className="grid gap-6 lg:grid-cols-2">
					<EmployeeManager teamSlug={currentTeam.slug} employees={employees} stores={stores} />

					<EmailAccountManager
						teamSlug={currentTeam.slug}
						employees={employees}
						accounts={emailAccounts}
					/>
				</div>
			</div>
		</>
	);
}

InventoryShow.layout = (props: { currentTeam?: { slug: string } | null; asset: AssetDetail }) => ({
	breadcrumbs: [
		{
			title: 'Inventario',
			href: props.currentTeam ? inventoryIndex(props.currentTeam.slug).url : '/',
		},
		{
			title: `Equipo #${props.asset.id}`,
			href: props.currentTeam
				? showAsset({
						current_team: props.currentTeam.slug,
						computerAsset: props.asset.id,
					}).url
				: '/',
		},
	],
});
