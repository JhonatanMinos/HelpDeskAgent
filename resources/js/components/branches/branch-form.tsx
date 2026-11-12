import { useForm } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import { useEffect } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { store as storeBranch, update as updateBranch } from '@/routes/branches';

/**
 * La sucursal que consume el formulario.
 *
 * El backend entrega el mismo contrato en el alta y en la edición: en el alta
 * todas las claves vienen en null, así que el formulario solo conoce una
 * forma de trabajar y las dos páginas comparten los mismos campos.
 */
export type BranchFormBranch = {
	id: number | null;
	store_code: string | null;
	name: string | null;
	company: number | null;
	base_ip: string | null;
	address: string | null;
	neighborhood: string | null;
	city: string | null;
	postal_code: string | null;
	state: string | null;
	lat: number | null;
	lng: number | null;
};

/** Segmentos de empresa admitidos por el esquema de sucursales. */
export type BranchCompanyOption = {
	value: number;
	label: string;
};

type BranchFormProps = {
	branch: BranchFormBranch;
	companies: BranchCompanyOption[];
	teamSlug: string;
	mode: 'create' | 'edit';
};

const SELECT_CLASS =
	'mt-1 min-h-10 w-full rounded-lg border border-input bg-background px-3 py-2 text-sm outline-none transition focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30';

export function BranchForm({ branch, companies, teamSlug, mode }: BranchFormProps) {
	const form = useForm({
		store_code: branch.store_code ?? '',
		name: branch.name ?? '',
		// La empresa es obligatoria: el formulario arranca en el primer segmento
		// que admite el esquema para no dejar el alta en un estado inválido.
		company: branch.company === null ? String(companies[0]?.value ?? '') : String(branch.company),
		base_ip: branch.base_ip ?? '',
		address: branch.address ?? '',
		neighborhood: branch.neighborhood ?? '',
		city: branch.city ?? '',
		postal_code: branch.postal_code ?? '',
		state: branch.state ?? '',
		lat: branch.lat === null ? '' : String(branch.lat),
		lng: branch.lng === null ? '' : String(branch.lng),
	});
	const { data, setData, post, patch, processing, errors } = form;

	// El formulario captura texto, pero el backend espera la empresa y las
	// coordenadas como números y null en lo que se deja vacío.
	useEffect(() => {
		form.transform((values) => ({
			store_code: values.store_code,
			name: values.name,
			company: values.company === '' ? null : Number(values.company),
			base_ip: values.base_ip,
			address: values.address || null,
			neighborhood: values.neighborhood || null,
			city: values.city || null,
			postal_code: values.postal_code || null,
			state: values.state || null,
			lat: values.lat === '' ? null : Number(values.lat),
			lng: values.lng === '' ? null : Number(values.lng),
		}));
	}, [form]);

	const submit = (event: React.FormEvent) => {
		event.preventDefault();

		if (mode === 'create') {
			post(storeBranch({ current_team: teamSlug }).url, { preserveScroll: true });

			return;
		}

		if (branch.id === null) {
			return;
		}

		patch(updateBranch({ current_team: teamSlug, branch: branch.id }).url, {
			preserveScroll: true,
		});
	};

	return (
		<Card className="shadow-none">
			<CardHeader className="pb-2">
				<CardTitle className="flex items-center gap-2 text-sm font-medium">
					<Building2 className="size-4 text-primary" />
					{mode === 'create' ? 'Datos de la sucursal' : 'Actualizar sucursal'}
				</CardTitle>
			</CardHeader>
			<CardContent>
				<form onSubmit={submit} className="space-y-4">
					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="branch-store_code" className="text-sm font-medium">
								Código
							</label>
							<Input
								id="branch-store_code"
								required
								value={data.store_code}
								onChange={(event) => setData('store_code', event.target.value)}
								className="mt-1"
								placeholder="Ej. S0001"
							/>
							{errors.store_code && (
								<p className="mt-1 text-xs text-destructive">{errors.store_code}</p>
							)}
						</div>

						<div>
							<label htmlFor="branch-name" className="text-sm font-medium">
								Nombre
							</label>
							<Input
								id="branch-name"
								required
								value={data.name}
								onChange={(event) => setData('name', event.target.value)}
								className="mt-1"
								placeholder="Ej. Sucursal Centro"
							/>
							{errors.name && <p className="mt-1 text-xs text-destructive">{errors.name}</p>}
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="branch-company" className="text-sm font-medium">
								Compañía
							</label>
							<select
								id="branch-company"
								className={SELECT_CLASS}
								value={data.company}
								onChange={(event) => setData('company', event.target.value)}
							>
								{companies.map((company) => (
									<option key={company.value} value={company.value}>
										{company.label}
									</option>
								))}
							</select>
							{errors.company && <p className="mt-1 text-xs text-destructive">{errors.company}</p>}
						</div>

						<div>
							<label htmlFor="branch-base_ip" className="text-sm font-medium">
								IP base
							</label>
							<Input
								id="branch-base_ip"
								required
								value={data.base_ip}
								onChange={(event) => setData('base_ip', event.target.value)}
								className="mt-1"
								placeholder="Ej. 192.168.1.100"
							/>
							{errors.base_ip && <p className="mt-1 text-xs text-destructive">{errors.base_ip}</p>}
							<p className="mt-1 text-xs text-muted-foreground">
								De esta IP base se derivan las IPs de los dispositivos: VPN, checador, servidor y
								cajas.
							</p>
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="branch-address" className="text-sm font-medium">
								Dirección
							</label>
							<Input
								id="branch-address"
								value={data.address}
								onChange={(event) => setData('address', event.target.value)}
								className="mt-1"
								placeholder="Ej. Av. Reforma 222"
							/>
							{errors.address && <p className="mt-1 text-xs text-destructive">{errors.address}</p>}
						</div>

						<div>
							<label htmlFor="branch-neighborhood" className="text-sm font-medium">
								Colonia
							</label>
							<Input
								id="branch-neighborhood"
								value={data.neighborhood}
								onChange={(event) => setData('neighborhood', event.target.value)}
								className="mt-1"
								placeholder="Ej. Juárez"
							/>
							{errors.neighborhood && (
								<p className="mt-1 text-xs text-destructive">{errors.neighborhood}</p>
							)}
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="branch-city" className="text-sm font-medium">
								Ciudad/Municipio
							</label>
							<Input
								id="branch-city"
								value={data.city}
								onChange={(event) => setData('city', event.target.value)}
								className="mt-1"
								placeholder="Ej. Ciudad de México"
							/>
							{errors.city && <p className="mt-1 text-xs text-destructive">{errors.city}</p>}
						</div>

						<div>
							<label htmlFor="branch-postal_code" className="text-sm font-medium">
								Código postal
							</label>
							<Input
								id="branch-postal_code"
								value={data.postal_code}
								onChange={(event) => setData('postal_code', event.target.value)}
								className="mt-1"
								placeholder="Ej. 06600"
							/>
							{errors.postal_code && (
								<p className="mt-1 text-xs text-destructive">{errors.postal_code}</p>
							)}
						</div>
					</div>

					<div className="grid gap-4 sm:grid-cols-2">
						<div>
							<label htmlFor="branch-state" className="text-sm font-medium">
								Estado
							</label>
							<Input
								id="branch-state"
								value={data.state}
								onChange={(event) => setData('state', event.target.value)}
								className="mt-1"
								placeholder="Ej. CDMX"
							/>
							{errors.state && <p className="mt-1 text-xs text-destructive">{errors.state}</p>}
						</div>

						<div className="grid grid-cols-2 gap-4">
							<div>
								<label htmlFor="branch-lat" className="text-sm font-medium">
									Latitud
								</label>
								<Input
									id="branch-lat"
									type="number"
									step="any"
									min={-90}
									max={90}
									value={data.lat}
									onChange={(event) => setData('lat', event.target.value)}
									className="mt-1"
									placeholder="19.4326"
								/>
								{errors.lat && <p className="mt-1 text-xs text-destructive">{errors.lat}</p>}
							</div>

							<div>
								<label htmlFor="branch-lng" className="text-sm font-medium">
									Longitud
								</label>
								<Input
									id="branch-lng"
									type="number"
									step="any"
									min={-180}
									max={180}
									value={data.lng}
									onChange={(event) => setData('lng', event.target.value)}
									className="mt-1"
									placeholder="-99.1332"
								/>
								{errors.lng && <p className="mt-1 text-xs text-destructive">{errors.lng}</p>}
							</div>
						</div>
					</div>

					<div className="flex flex-wrap items-center gap-2">
						<Button type="submit" disabled={processing}>
							{mode === 'create' ? 'Registrar sucursal' : 'Guardar cambios'}
						</Button>
					</div>
				</form>
			</CardContent>
		</Card>
	);
}
