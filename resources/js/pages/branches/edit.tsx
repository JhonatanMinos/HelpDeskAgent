import type { PageProps as InertiaPageProps } from '@inertiajs/core';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import {
	type BranchCompanyOption,
	BranchForm,
	type BranchFormBranch,
} from '@/components/branches/branch-form';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { index as branches, edit as editBranch, show as showBranch } from '@/routes/branches';

type PageProps = InertiaPageProps & {
	branch: BranchFormBranch;
	companies: BranchCompanyOption[];
};

export default function EditBranch() {
	const currentTeam = useCurrentTeam();
	const { branch, companies } = usePage<PageProps>().props;

	return (
		<>
			<Head title={`Editar ${branch.name ?? 'sucursal'}`} />

			<div className="mx-auto flex w-full max-w-7xl flex-col gap-6 p-4 md:p-6">
				<div className="flex items-center gap-2">
					<Link
						href={branches({ current_team: currentTeam.slug }).url}
						className="inline-flex items-center gap-2 text-sm text-muted-foreground hover:text-foreground"
					>
						<ArrowLeft className="size-4" />
						Volver a sucursales
					</Link>
				</div>

				<header>
					<p className="mb-2 text-xs font-semibold uppercase tracking-widest text-primary">
						Operación de sucursales
					</p>
					<h1 className="text-2xl font-semibold tracking-tight md:text-3xl">
						Editar {branch.name ?? 'sucursal'}
					</h1>
					<p className="mt-2 text-sm text-muted-foreground">
						Corrige los datos de la sucursal. El equipo y la conectividad los decide la aplicación.
					</p>
				</header>

				<BranchForm branch={branch} companies={companies} teamSlug={currentTeam.slug} mode="edit" />
			</div>
		</>
	);
}

EditBranch.layout = (props: {
	currentTeam?: { slug: string } | null;
	branch: BranchFormBranch;
}) => ({
	breadcrumbs: [
		{
			title: 'Sucursales',
			href: props.currentTeam ? branches({ current_team: props.currentTeam.slug }).url : '/',
		},
		{
			title: props.branch.name ?? 'Sucursal',
			href:
				props.currentTeam && props.branch.id !== null
					? showBranch({ current_team: props.currentTeam.slug, branch: props.branch.id }).url
					: '/',
		},
		{
			title: 'Editar sucursal',
			href:
				props.currentTeam && props.branch.id !== null
					? editBranch({ current_team: props.currentTeam.slug, branch: props.branch.id }).url
					: '/',
		},
	],
});
