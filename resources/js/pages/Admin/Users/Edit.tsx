import { Head, Link, useForm } from '@inertiajs/react';
import { Info } from 'lucide-react';
import type { FormEvent } from 'react';

import UserController from '@/actions/App/Http/Controllers/UserController';
import { FormActions } from '@/components/form-actions';
import { FormCheckbox, FormField } from '@/components/form-field';
import { FormPage } from '@/components/form-page';
import { PageHeader } from '@/components/page-header';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Card, CardContent } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { PasswordForm } from '@/components/users/password-form';
import UserIdentityFields from '@/components/users/user-identity-fields';
import { edit as profileEdit } from '@/routes/profile';
import type { Role, RoleOption, User } from '@/types';

interface Props {
    user: User & { roles: Role[] };
    roles: RoleOption[];
    /** Lo que exige la regla del servidor en este entorno (`DeploymentEnvironment::passwordRequirements`). */
    passwordRequirements: string;
    can: { changePassword: boolean };
}

const UsersEdit = ({ user, roles, passwordRequirements, can }: Props) => {
    const { data, setData, post, put, transform, processing, errors } = useForm(
        {
            name: user.name,
            email: user.email ? user.email.toLowerCase() : '',
            job_title: user.job_title ?? '',
            phone: user.phone ?? '',
            signature: null as File | null,
            remove_signature: false,
            role: user.roles[0]?.name ?? '',
            is_active: user.is_active ?? true,
        },
    );

    const handleSubmit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();

        if (data.signature instanceof File) {
            transform((currentData) => ({
                ...currentData,
                _method: 'put',
            }));
            post(UserController.update.url(user.id), {
                forceFormData: true,
            });
        } else {
            transform((currentData) => currentData);
            put(UserController.update.url(user.id));
        }
    };

    return (
        <>
            <Head title="Editar usuario" />
            <FormPage width="narrow">
                <PageHeader
                    title="Editar usuario"
                    description="Actualiza la información, rol y permisos del usuario."
                />

                <form noValidate onSubmit={handleSubmit} className="space-y-6">
                    <Card>
                        <CardContent className="space-y-6">
                            <UserIdentityFields
                                data={data}
                                setData={setData}
                                errors={errors}
                                currentSignatureUrl={user.signature_url}
                                disabled={processing}
                            />

                            <div className="space-y-6 border-t border-border pt-6">
                                <FormField
                                    id="role"
                                    label="Rol"
                                    required
                                    error={errors.role}
                                >
                                    {(control) => (
                                        <Select
                                            value={data.role}
                                            onValueChange={(val) =>
                                                setData('role', val)
                                            }
                                            disabled={processing}
                                        >
                                            <SelectTrigger {...control}>
                                                <SelectValue placeholder="Seleccionar rol..." />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {roles.map((role) => (
                                                    <SelectItem
                                                        key={role.id}
                                                        value={role.name}
                                                    >
                                                        {role.label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    )}
                                </FormField>

                                <FormCheckbox
                                    id="is_active"
                                    label="Usuario activo"
                                    error={errors.is_active}
                                    checked={data.is_active}
                                    onCheckedChange={(checked) =>
                                        setData('is_active', checked === true)
                                    }
                                    disabled={processing}
                                />
                            </div>
                        </CardContent>
                    </Card>

                    <FormActions
                        submitLabel="Guardar cambios"
                        processing={processing}
                        cancelHref={UserController.index.url()}
                    />
                </form>

                {can.changePassword ? (
                    <PasswordForm
                        url={UserController.updatePassword.url(user.id)}
                        description="Para quien no puede usar «¿Olvidaste tu contraseña?». Al guardarla se cierran sus sesiones abiertas."
                        passwordRequirements={passwordRequirements}
                    />
                ) : (
                    // La propia cuenta: aquí no se pide la contraseña actual.
                    <Alert variant="info">
                        <Info className="h-4 w-4" />
                        <AlertDescription>
                            Tu contraseña se cambia en{' '}
                            <Link
                                href={profileEdit()}
                                className="underline underline-offset-4"
                            >
                                tu perfil
                            </Link>
                            .
                        </AlertDescription>
                    </Alert>
                )}
            </FormPage>
        </>
    );
};

UsersEdit.layout = (props: Props) => ({
    breadcrumbs: [
        { title: 'Usuarios', href: UserController.index() },
        { title: props.user.name, href: UserController.edit(props.user.id) },
    ],
});

export default UsersEdit;
