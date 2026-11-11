import type { PageProps as InertiaPageProps } from '@inertiajs/core';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Mail, Package, PackageCheck, Plus, Search, UserCheck, Users, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { PaginationGeneric } from '@/components/paginationUI';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
	Dialog,
	DialogContent,
	DialogFooter,
	DialogHeader,
	DialogTitle,
	DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useCurrentTeam } from '@/hooks/use-current-team';
import {
	index as inventoryIndex,
	show as showAsset,
	store as storeAsset,
} from '@/routes/inventory';

type AssetType = 'laptop' | 'desktop' | 'server' | 'monitor' | 'printer' | 'other';
type AssetStatus = 'available' | 'assigned' | 'maintenance' | 'retired';

interface AssetRow {
	id: number;
	type: AssetType;
	status: AssetStatus;
	brand: string | null;
	model: string | null;
	serial_number: string | null;
	purchased_at: string | null;
	store: { id: number; name: string } | null;
	assignee: { id: number; name: string } | null;
}

interface PaginationData<T> {
	data: T[];
	prev_page_url: string | null;
	next_page_url: string | null;
	current_page?: number;
	last_page?: number;
	from?: number | null;
	to?: number | null;
	total?: number;
}

interface FilterState {
	search: string;
	status: string;
	type: string;
	store_id: string;
	assigned_employee_id: string;
}

interface PageProps extends InertiaPageProps {
	assets: PaginationData<AssetRow>;
	dashboard: {
		assets: { total: number; available: number; assigned: number };
		employees: { total: number };
		emailAccounts: { total: number };
	};
	filters: Partial<FilterState>;
	stores: Array<{ id: number; name: string }>;
	employees: Array<{ id: number; name: string }>;
}

const STATUS_LABEL: Record<AssetStatus, string> = {
	available: 'Disponible',
	assigned: 'Asignado',
	maintenance: 'En mantenimiento',
	retired: 'De baja',
};

// Los colores siguen la convención de los badges de tickets: cada estado
// tiene su propia tinta para que se lea de un vistazo.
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

const SELECT_CLASS =
	'mt-1 min-h-10 w-full rounded-lg border border-input bg-background px-3 py-2 text-sm outline-none transition focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30';

function toQuery(state: FilterState): Record<string, string> {
	const query: Record<string, string> = {};

	if (state.search.trim()) {
		query.search = state.search.trim();
	}

	if (state.status) {
		query.status = state.status;
	}

	if (state.type) {
		query.type = state.type;
	}

	if (state.store_id) {
		query.store_id = state.store_id;
	}

	if (state.assigned_employee_id) {
		query.assigned_employee_id = state.assigned_employee_id;
	}

	return query;
}

function RegisterAssetDialog({
	teamSlug,
	stores,
	employees,
}: {
	teamSlug: string;
	stores: Array<{ id: number; name: string }>;
	employees: Array<{ id: number; name: string }>;
}) {
	const [open, setOpen] = useState(false);
	const form = useForm({
		type: 'laptop' as AssetType,
		status: 'available' as AssetStatus,
		brand: '',
		model: '',
		serial_number: '',
		store_id: '',
		assigned_employee_id: '',
		purchased_at: '',
		notes: '',
	});
	const { data, setData, post, processing, errors, reset } = form;

	// Un select vacío tiene que viajar como null: el servicio trata '' y null
	// de forma distinta y un '' no corresponde a ninguna sucursal ni empleado.
	useEffect(() => {
		form.transform((values) => ({
			type: values.type,
			status: values.status,
			brand: values.brand || null,
			model: values.model || null,
			serial_number: values.serial_number || null,
			purchased_at: values.purchased_at || null,
			notes: values.notes || null,
			store_id: values.store_id || null,
			assigned_employee_id: values.assigned_employee_id || null,
		}));
	}, [form]);

	const submit = (event: React.FormEvent) => {
		event.preventDefault();

		post(storeAsset({ current_team: teamSlug }).url, {
			preserveScroll: true,
			onSuccess: () => {
				setOpen(false);
				reset();
			},
		});
	};

	const changeStatus = (status: AssetStatus) => {
		setData('status', status);

		// Fuera del estado 'assigned' no puede haber responsable: el backend
		// rechaza esa combinación, así que la vista lo resuelve de entrada.
		if (status !== 'assigned') {
			setData('assigned_employee_id', '');
		}
	};

	return (
		<Dialog open={open} onOpenChange={setOpen}>
			<DialogTrigger asChild>
				<Button>
					<Plus />
					Registrar equipo
				</Button>
			</DialogTrigger>

			<DialogContent className="max-h-[85dvh] overflow-y-auto rounded-2xl sm:max-w-lg">
				<DialogHeader>
					<DialogTitle>Registrar equipo</DialogTitle>
				</DialogHeader>

				<form onSubmit={submit} className="space-y-4">
					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-create-type" className="text-sm font-medium">
								Tipo de equipo
							</label>
							<select
								id="inventory-create-type"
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
							<label htmlFor="inventory-create-status" className="text-sm font-medium">
								Estado
							</label>
							<select
								id="inventory-create-status"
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
							<label htmlFor="inventory-create-brand" className="text-sm font-medium">
								Marca
							</label>
							<Input
								id="inventory-create-brand"
								value={data.brand}
								onChange={(event) => setData('brand', event.target.value)}
								className="mt-1"
								placeholder="Ej. Dell"
							/>
							{errors.brand && <p className="mt-1 text-xs text-destructive">{errors.brand}</p>}
						</div>

						<div>
							<label htmlFor="inventory-create-model" className="text-sm font-medium">
								Modelo
							</label>
							<Input
								id="inventory-create-model"
								value={data.model}
								onChange={(event) => setData('model', event.target.value)}
								className="mt-1"
								placeholder="Ej. Latitude 5450"
							/>
							{errors.model && <p className="mt-1 text-xs text-destructive">{errors.model}</p>}
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="inventory-create-serial_number" className="text-sm font-medium">
								Número de serie
							</label>
							<Input
								id="inventory-create-serial_number"
								value={data.serial_number}
								onChange={(event) => setData('serial_number', event.target.value)}
								className="mt-1"
								placeholder="Ej. 8F3K2Q1"
							/>
							{errors.serial_number && (
								<p className="mt-1 text-xs text-destructive">{errors.serial_number}</p>
							)}
						</div>

						<div>
							<label htmlFor="inventory-create-purchased_at" className="text-sm font-medium">
								Fecha de compra
							</label>
							<Input
								id="inventory-create-purchased_at"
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
							<label htmlFor="inventory-create-store_id" className="text-sm font-medium">
								Sucursal
							</label>
							<select
								id="inventory-create-store_id"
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
								htmlFor="inventory-create-assigned_employee_id"
								className="text-sm font-medium"
							>
								Responsable
							</label>
							<select
								id="inventory-create-assigned_employee_id"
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
						<label htmlFor="inventory-create-notes" className="text-sm font-medium">
							Notas
						</label>
						<Textarea
							id="inventory-create-notes"
							rows={3}
							value={data.notes}
							onChange={(event) => setData('notes', event.target.value)}
							className="mt-1"
							placeholder="Accesorios, garantía, condición física..."
						/>
						{errors.notes && <p className="mt-1 text-xs text-destructive">{errors.notes}</p>}
					</div>

					<DialogFooter>
						<Button
							type="button"
							variant="outline"
							disabled={processing}
							onClick={() => setOpen(false)}
						>
							Cancelar
						</Button>
						<Button type="submit" disabled={processing}>
							Registrar equipo
						</Button>
					</DialogFooter>
				</form>
			</DialogContent>
		</Dialog>
	);
}

export default function InventoryIndex() {
	const currentTeam = useCurrentTeam();
	const { assets, dashboard, filters, stores, employees } = usePage<PageProps>().props;

	const [filterState, setFilterState] = useState<FilterState>(() => ({
		search: filters.search ?? '',
		status: filters.status ?? '',
		type: filters.type ?? '',
		store_id: filters.store_id ?? '',
		assigned_employee_id: filters.assigned_employee_id ?? '',
	}));
	const [searchInput, setSearchInput] = useState(filters.search ?? '');
	const isFirstRender = useRef(true);

	// La búsqueda se confirma con un debounce: la URL no se escribe con cada
	// tecla, solo cuando el usuario deja de teclear.
	useEffect(() => {
		const timer = setTimeout(() => {
			setFilterState((current) =>
				current.search === searchInput ? current : { ...current, search: searchInput }
			);
		}, 350);

		return () => clearTimeout(timer);
	}, [searchInput]);

	// Los filtros confirmados viajan a la URL: la vista queda compartible y el
	// botón atrás devuelve al estado anterior del listado.
	useEffect(() => {
		if (isFirstRender.current) {
			isFirstRender.current = false;
			return;
		}

		router.get(inventoryIndex({ current_team: currentTeam.slug }).url, toQuery(filterState), {
			preserveState: true,
			preserveScroll: true,
		});
	}, [filterState, currentTeam.slug]);

	const updateFilter = (key: keyof FilterState, value: string) => {
		setFilterState((current) => ({ ...current, [key]: value, search: searchInput }));
	};

	const clearFilters = () => {
		setSearchInput('');
		setFilterState({ search: '', status: '', type: '', store_id: '', assigned_employee_id: '' });
	};

	// Los filtros ya aplicados deciden el estado vacío: el inventario puede
	// estar vacío de verdad o simplemente no coincidir con lo que se pidió.
	const hasAppliedFilters =
		Boolean(filterState.search) ||
		Boolean(filterState.status) ||
		Boolean(filterState.type) ||
		Boolean(filterState.store_id) ||
		Boolean(filterState.assigned_employee_id);

	const hasActiveFilters = hasAppliedFilters || Boolean(searchInput);

	return (
		<>
			<Head title="Inventario" />

			<div className="mx-auto flex w-full max-w-7xl flex-col gap-6 p-4 md:p-6">
				<header className="flex flex-wrap items-center justify-between gap-3">
					<div>
						<p className="mb-2 text-xs font-semibold uppercase tracking-widest text-primary">
							Inventario de equipos
						</p>
						<h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Inventario</h1>
						<p className="mt-2 text-sm text-muted-foreground">
							Registra el equipo de cómputo, quién lo tiene y en qué estado está.
						</p>
					</div>
					<RegisterAssetDialog teamSlug={currentTeam.slug} stores={stores} employees={employees} />
				</header>

				<div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
					<Card className="border-primary/15 bg-primary/5 shadow-none">
						<CardContent className="flex items-start justify-between gap-4">
							<div>
								<p className="text-sm text-muted-foreground">Equipos registrados</p>
								<p className="mt-3 text-3xl font-semibold tracking-tight tabular-nums">
									{dashboard.assets.total}
								</p>
								<p className="mt-1 text-xs text-muted-foreground">En el equipo actual</p>
							</div>
							<Package className="size-5 text-primary" />
						</CardContent>
					</Card>
					<Card className="shadow-none">
						<CardContent className="flex items-start justify-between gap-4">
							<div>
								<p className="text-sm text-muted-foreground">Disponibles</p>
								<p className="mt-3 text-3xl font-semibold tracking-tight tabular-nums text-emerald-600 dark:text-emerald-400">
									{dashboard.assets.available}
								</p>
								<p className="mt-1 text-xs text-muted-foreground">Listos para entregarse</p>
							</div>
							<PackageCheck className="size-5 text-emerald-600 dark:text-emerald-400" />
						</CardContent>
					</Card>
					<Card className="shadow-none">
						<CardContent className="flex items-start justify-between gap-4">
							<div>
								<p className="text-sm text-muted-foreground">Asignados</p>
								<p className="mt-3 text-3xl font-semibold tracking-tight tabular-nums text-blue-600 dark:text-blue-400">
									{dashboard.assets.assigned}
								</p>
								<p className="mt-1 text-xs text-muted-foreground">En manos de alguien</p>
							</div>
							<UserCheck className="size-5 text-blue-600 dark:text-blue-400" />
						</CardContent>
					</Card>
					<Card className="shadow-none">
						<CardContent className="flex items-start justify-between gap-4">
							<div>
								<p className="text-sm text-muted-foreground">Empleados</p>
								<p className="mt-3 text-3xl font-semibold tracking-tight tabular-nums">
									{dashboard.employees.total}
								</p>
								<p className="mt-1 text-xs text-muted-foreground">Personas inventariadas</p>
							</div>
							<Users className="size-5 text-muted-foreground" />
						</CardContent>
					</Card>
					<Card className="shadow-none">
						<CardContent className="flex items-start justify-between gap-4">
							<div>
								<p className="text-sm text-muted-foreground">Cuentas de correo</p>
								<p className="mt-3 text-3xl font-semibold tracking-tight tabular-nums">
									{dashboard.emailAccounts.total}
								</p>
								<p className="mt-1 text-xs text-muted-foreground">Direcciones registradas</p>
							</div>
							<Mail className="size-5 text-muted-foreground" />
						</CardContent>
					</Card>
				</div>

				<section className="rounded-xl border bg-card p-4">
					<div className="grid gap-4 md:grid-cols-2 xl:grid-cols-5">
						<div className="xl:col-span-2">
							<label htmlFor="inventory-filter-search" className="text-sm font-medium">
								Buscar
							</label>
							<div className="relative mt-1">
								<Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
								<Input
									id="inventory-filter-search"
									value={searchInput}
									onChange={(event) => setSearchInput(event.target.value)}
									className="pl-9"
									placeholder="Serie, marca o modelo"
								/>
							</div>
						</div>

						<div>
							<label htmlFor="inventory-filter-status" className="text-sm font-medium">
								Estado
							</label>
							<select
								id="inventory-filter-status"
								className={SELECT_CLASS}
								value={filterState.status}
								onChange={(event) => updateFilter('status', event.target.value)}
							>
								<option value="">Todos los estados</option>
								{Object.entries(STATUS_LABEL).map(([value, label]) => (
									<option key={value} value={value}>
										{label}
									</option>
								))}
							</select>
						</div>

						<div>
							<label htmlFor="inventory-filter-type" className="text-sm font-medium">
								Tipo
							</label>
							<select
								id="inventory-filter-type"
								className={SELECT_CLASS}
								value={filterState.type}
								onChange={(event) => updateFilter('type', event.target.value)}
							>
								<option value="">Todos los tipos</option>
								{Object.entries(TYPE_LABEL).map(([value, label]) => (
									<option key={value} value={value}>
										{label}
									</option>
								))}
							</select>
						</div>

						<div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-1">
							<div>
								<label htmlFor="inventory-filter-store_id" className="text-sm font-medium">
									Sucursal
								</label>
								<select
									id="inventory-filter-store_id"
									className={SELECT_CLASS}
									value={filterState.store_id}
									onChange={(event) => updateFilter('store_id', event.target.value)}
								>
									<option value="">Todas las sucursales</option>
									{stores.map((store) => (
										<option key={store.id} value={store.id}>
											{store.name}
										</option>
									))}
								</select>
							</div>

							<div>
								<label
									htmlFor="inventory-filter-assigned_employee_id"
									className="text-sm font-medium"
								>
									Responsable
								</label>
								<select
									id="inventory-filter-assigned_employee_id"
									className={SELECT_CLASS}
									value={filterState.assigned_employee_id}
									onChange={(event) => updateFilter('assigned_employee_id', event.target.value)}
								>
									<option value="">Todos los responsables</option>
									{employees.map((employee) => (
										<option key={employee.id} value={employee.id}>
											{employee.name}
										</option>
									))}
								</select>
							</div>
						</div>
					</div>

					{hasActiveFilters && (
						<div className="mt-4 flex flex-wrap items-center gap-3 border-t pt-4">
							<p className="text-xs text-muted-foreground">El listado está filtrado.</p>
							<Button type="button" variant="outline" size="sm" onClick={clearFilters}>
								<X />
								Limpiar filtros
							</Button>
						</div>
					)}
				</section>

				<div className="min-w-0 overflow-hidden rounded-xl border bg-card">
					<Table>
						<TableHeader className="bg-muted/60">
							<TableRow className="transition-colors hover:bg-white/5">
								<TableHead
									scope="col"
									className="px-4 py-3 text-left text-xs uppercase tracking-wide text-muted-foreground"
								>
									Tipo
								</TableHead>
								<TableHead
									scope="col"
									className="px-4 py-3 text-left text-xs uppercase tracking-wide text-muted-foreground"
								>
									Equipo
								</TableHead>
								<TableHead
									scope="col"
									className="px-4 py-3 text-left text-xs uppercase tracking-wide text-muted-foreground"
								>
									No. de serie
								</TableHead>
								<TableHead
									scope="col"
									className="px-4 py-3 text-left text-xs uppercase tracking-wide text-muted-foreground"
								>
									Sucursal
								</TableHead>
								<TableHead
									scope="col"
									className="px-4 py-3 text-left text-xs uppercase tracking-wide text-muted-foreground"
								>
									Responsable
								</TableHead>
								<TableHead
									scope="col"
									className="px-4 py-3 text-left text-xs uppercase tracking-wide text-muted-foreground"
								>
									Estado
								</TableHead>
								<TableHead
									scope="col"
									className="px-4 py-3 text-left text-xs uppercase tracking-wide text-muted-foreground"
								>
									<span className="sr-only">Acciones</span>
								</TableHead>
							</TableRow>
						</TableHeader>
						<TableBody>
							{assets.data.length === 0 ? (
								<TableRow>
									<TableCell colSpan={7} className="h-48 px-6 text-center">
										{hasAppliedFilters ? (
											<>
												<p className="font-medium">No hay resultados para estos filtros</p>
												<p className="mt-2 text-sm text-muted-foreground">
													Prueba con otra búsqueda o quita los filtros para ver todo el inventario.
												</p>
												<Button
													type="button"
													variant="outline"
													size="sm"
													className="mt-4"
													onClick={clearFilters}
												>
													Limpiar filtros
												</Button>
											</>
										) : (
											<>
												<p className="font-medium">Todavía no hay equipos registrados</p>
												<p className="mt-2 text-sm text-muted-foreground">
													Registra el primer equipo de cómputo para empezar el inventario del
													equipo.
												</p>
											</>
										)}
									</TableCell>
								</TableRow>
							) : (
								assets.data.map((asset) => (
									<TableRow key={asset.id}>
										<TableCell className="px-4 py-3 text-left">
											<Badge variant="secondary">{TYPE_LABEL[asset.type] ?? asset.type}</Badge>
										</TableCell>
										<TableCell className="px-4 py-3 text-left">
											<span className="font-medium">
												{[asset.brand, asset.model].filter(Boolean).join(' ') || 'Sin descripción'}
											</span>
											{asset.purchased_at && (
												<span className="block text-xs text-muted-foreground">
													Compra: {asset.purchased_at}
												</span>
											)}
										</TableCell>
										<TableCell className="px-4 py-3 text-left text-muted-foreground">
											{asset.serial_number ?? '—'}
										</TableCell>
										<TableCell className="px-4 py-3 text-left text-muted-foreground">
											{asset.store?.name ?? 'Sin sucursal'}
										</TableCell>
										<TableCell className="px-4 py-3 text-left text-muted-foreground">
											{asset.assignee?.name ?? 'Sin responsable'}
										</TableCell>
										<TableCell className="px-4 py-3 text-left">
											<Badge
												variant="outline"
												className={STATUS_CLASS[asset.status] ?? STATUS_CLASS.retired}
											>
												{STATUS_LABEL[asset.status] ?? asset.status}
											</Badge>
										</TableCell>
										<TableCell className="px-4 py-3 text-right">
											<Link
												href={
													showAsset({
														current_team: currentTeam.slug,
														computerAsset: asset.id,
													}).url
												}
												className="text-sm font-medium text-primary hover:underline"
											>
												Ver detalle
											</Link>
										</TableCell>
									</TableRow>
								))
							)}
						</TableBody>
					</Table>

					<PaginationGeneric pagination={assets} />
				</div>
			</div>
		</>
	);
}

InventoryIndex.layout = (props: { currentTeam?: { slug: string } | null }) => ({
	breadcrumbs: [
		{
			title: 'Inventario',
			href: props.currentTeam ? inventoryIndex(props.currentTeam.slug).url : '/',
		},
	],
});
