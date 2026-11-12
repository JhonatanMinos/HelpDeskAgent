import { Head, Link, router, usePage } from '@inertiajs/react';
import {
	ArrowLeft,
	CreditCard,
	Fingerprint,
	Loader2,
	MapPin,
	Pencil,
	Printer,
	Radar,
	Router,
	Server,
	Trash2,
	Wifi,
	WifiOff,
} from 'lucide-react';
import { useState } from 'react';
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
import { useCurrentTeam } from '@/hooks/use-current-team';
import { useStatePing } from '@/hooks/use-store-ping';
import { NetworkTopology } from '@/pages/branches/network-topology';
import {
	index as branches,
	destroy as destroyBranch,
	edit as editBranch,
	show as showBranch,
} from '@/routes/branches';

type DeviceKey = 'vpn' | 'checador' | 'servidor' | 'caja_1' | 'caja_2';
type DeviceNode = {
	key: string;
	label: string;
	ip: string;
	status: 'online' | 'warning' | 'offline' | 'unknown';
	latencyMs?: number | null;
};

interface StoreDetail {
	id: number;
	store_code: string;
	name: string;
	company: number;
	base_ip: string;
	status: 'online' | 'offline' | 'unknown';
	address: string | null;
	city: string | null;
	state: string | null;
	last_seen_at: string | null;
}

interface PingHistoryRow {
	device_label: string;
	is_online: boolean;
	latency_ms: number | null;
	checked_at: string;
}

interface StorePrinter {
	id: number;
	name: string;
	modelo: string | null;
	type_conection: string | null;
}

interface PageProps {
	store: StoreDetail;
	deviceIps: Record<DeviceKey, string>;
	printers: StorePrinter[];
	recentPings: PingHistoryRow[];
}

const DEVICE_ICON: Record<DeviceKey, React.ElementType> = {
	vpn: Router,
	checador: Fingerprint,
	servidor: Server,
	caja_1: CreditCard,
	caja_2: CreditCard,
};

const DEVICE_KEYS = ['vpn', 'checador', 'servidor', 'caja_1', 'caja_2'] satisfies DeviceKey[];

function StatusBadge({ status }: { status: StoreDetail['status'] }) {
	const map = {
		online: {
			label: 'En línea',
			className: 'bg-emerald-500/15 text-emerald-500 border-emerald-500/30',
		},
		offline: {
			label: 'Sin conexión',
			className: 'bg-red-500/15 text-red-500 border-red-500/30',
		},
		unknown: {
			label: 'Sin verificar',
			className: 'bg-amber-500/10 text-amber-700 border-amber-500/20 dark:text-amber-300',
		},
	} as const;
	const { label, className } = map[status];
	return (
		<Badge variant="outline" className={className}>
			{label}
		</Badge>
	);
}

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

export default function ShowStore({ store, deviceIps, printers, recentPings }: PageProps) {
	const currentTeam = useCurrentTeam();
	const { pingStore, isPinging } = useStatePing(currentTeam.slug);
	const pinging = isPinging(store.id);
	const [confirmingDelete, setConfirmingDelete] = useState(false);
	const [deleting, setDeleting] = useState(false);

	// Retirar una sucursal es decisión del dueño del equipo: el backend
	// responde 403 a los demás roles, así que la vista ni siquiera ofrece la
	// acción a quien no puede ejecutarla.
	const canDelete = usePage().props.currentTeam?.role === 'owner';

	const remove = () => {
		router.delete(destroyBranch({ current_team: currentTeam.slug, branch: store.id }).url, {
			preserveScroll: true,
			onStart: () => setDeleting(true),
			onFinish: () => {
				setDeleting(false);
				setConfirmingDelete(false);
			},
		});
	};

	const latestPingsByDevice = recentPings.reduce<Record<string, PingHistoryRow>>((acc, ping) => {
		if (ping.device_label && !acc[ping.device_label]) {
			acc[ping.device_label] = ping;
		}
		return acc;
	}, {});

	function toNode(key: DeviceKey, label: string, ip: string): DeviceNode {
		const result = latestPingsByDevice[key];
		return {
			key,
			label,
			ip,
			status: !result
				? 'unknown'
				: result.is_online
					? result.latency_ms && result.latency_ms > 500
						? 'warning'
						: 'online'
					: 'offline',
			latencyMs: result?.latency_ms ?? undefined,
		};
	}
	return (
		<>
			<Head title={store.name} />

			<div className="mx-auto flex w-full max-w-7xl flex-col gap-6 p-4 md:p-6">
				<div className="flex flex-wrap items-center justify-between gap-4">
					<div className="flex items-center gap-3">
						<Button variant="ghost" size="icon" asChild>
							<Link
								aria-label="Volver a sucursales"
								href={branches({ current_team: currentTeam.slug }).url}
							>
								<ArrowLeft size={16} />
							</Link>
						</Button>
						<div>
							<div className="flex flex-wrap items-center gap-2">
								<h1 className="text-2xl font-semibold tracking-tight">{store.name}</h1>
								<StatusBadge status={store.status} />
							</div>
							<p className="flex items-center gap-1 text-sm text-muted-foreground">
								{store.store_code}
								{store.city && (
									<>
										<MapPin size={12} className="ml-2" />
										{store.city}, {store.state}
									</>
								)}
							</p>
						</div>
					</div>

					<div className="flex flex-wrap items-center gap-2">
						<Button variant="outline" asChild>
							<Link href={editBranch({ current_team: currentTeam.slug, branch: store.id }).url}>
								<Pencil size={16} />
								Editar
							</Link>
						</Button>

						{canDelete && (
							<Button
								variant="outline"
								className="text-destructive hover:text-destructive"
								onClick={() => setConfirmingDelete(true)}
							>
								<Trash2 size={16} />
								Eliminar
							</Button>
						)}

						<Button onClick={() => pingStore(store.id)} disabled={pinging} aria-busy={pinging}>
							{pinging ? <Loader2 className="animate-spin" size={16} /> : <Radar size={16} />}
							{pinging ? 'Comprobando...' : 'Comprobar conexión'}
						</Button>
					</div>
				</div>

				<div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border bg-card px-5 py-3 text-xs text-muted-foreground">
					<span>
						{store.address ?? 'Sin dirección registrada'} · {store.base_ip}
					</span>
					<span>
						Última comprobación:{' '}
						{store.last_seen_at ? (
							<time dateTime={store.last_seen_at}>
								{new Date(store.last_seen_at).toLocaleString('es-MX')}
							</time>
						) : (
							'Sin comprobaciones'
						)}
					</span>
				</div>
				<div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
					{DEVICE_KEYS.map((key) => {
						const Icon = DEVICE_ICON[key];
						const device = deviceIps[key];
						return (
							<Card key={key} className="gap-3 shadow-none">
								<CardHeader className="pb-2">
									<div className="flex items-center gap-2 text-sm font-medium">
										<Icon size={20} className="text-primary" />
										{key}
									</div>
								</CardHeader>
								<CardContent>
									<code className="rounded-md bg-muted px-2 py-1 text-sm">{device}</code>
								</CardContent>
							</Card>
						);
					})}
					<Card>
						<CardHeader>
							<CardTitle className="flex items-center gap-2 text-sm font-medium">
								<Printer size={20} className="text-primary" />
								Impresoras
							</CardTitle>
						</CardHeader>
						<CardContent className="space-y-2">
							{printers.length === 0 && (
								<p className="text-sm text-muted-foreground">Sin impresoras registradas.</p>
							)}
							{printers.map((printer) => (
								<div key={printer.id} className="flex items-center justify-between text-sm">
									<div>
										<p className="font-medium">{printer.name}</p>
										<p className="text-xs text-muted-foreground">
											{printer.modelo} ·{printer.type_conection}
											{printer.type_conection === 'USB' && ' (vía servidor local)'}
										</p>
									</div>
								</div>
							))}
						</CardContent>
					</Card>
				</div>
				<div className="grid grid-cols-1 gap-4 sm:grid-cols-1 lg:grid-cols-2">
					<NetworkTopology
						vpn={toNode('vpn', 'Router/VPN', deviceIps.vpn)}
						checador={toNode('checador', 'Checador', deviceIps.checador)}
						servidor={toNode('servidor', 'Servidor', deviceIps.servidor)}
						caja1={toNode('caja_1', 'Caja 01', deviceIps.caja_1)}
						caja2={toNode('caja_2', 'Caja 02', deviceIps.caja_2)}
					/>
					<Card>
						<CardHeader>
							<CardTitle className="text-sm">Historial reciente de pings</CardTitle>
						</CardHeader>
						<CardContent>
							{recentPings.length === 0 ? (
								<p className="text-sm text-muted-foreground">Sin registros todavía.</p>
							) : (
								<div className="divide-y rounded-lg border">
									{recentPings.map((row) => (
										<div
											key={`${row.checked_at}:${row.device_label}:${row.is_online}:${row.latency_ms}`}
											className="flex flex-wrap items-center gap-3 px-4 py-3"
										>
											<div className="flex min-w-24 items-center gap-2">
												{row.is_online ? (
													<Wifi size={16} className="text-emerald-500" />
												) : (
													<WifiOff size={16} className="text-red-500" />
												)}
												<span className="truncate font-medium">{row.device_label}</span>
											</div>
											<div className="flex flex-1 items-center gap-3">
												<span className="w-14 text-right text-sm font-medium">
													{row.latency_ms == null ? '—' : `${row.latency_ms} ms`}
												</span>
											</div>
											<div className="text-xs text-muted-foreground sm:ml-auto sm:text-right">
												{new Date(row.checked_at).toLocaleString('es-MX')}
											</div>{' '}
										</div>
									))}
								</div>
							)}
						</CardContent>
					</Card>
				</div>

				<ConfirmDelete
					open={confirmingDelete}
					title="Eliminar sucursal"
					description="Se eliminará la sucursal del equipo. Sus dispositivos y su historial se conservan, pero las personas y los equipos que estaban ahí quedan sin sucursal. Esta acción no se puede deshacer."
					processing={deleting}
					onCancel={() => setConfirmingDelete(false)}
					onConfirm={remove}
				/>
			</div>
		</>
	);
}

ShowStore.layout = (props: { currentTeam?: { slug: string } | null; store: StoreDetail }) => ({
	breadcrumbs: [
		{
			title: 'Sucursales',
			href: props.currentTeam ? branches(props.currentTeam.slug) : '/',
		},
		{
			title: props.store.name,
			href: props.currentTeam
				? showBranch({
						current_team: props.currentTeam.slug,
						branch: props.store.id,
					}).url
				: '/',
		},
	],
});
