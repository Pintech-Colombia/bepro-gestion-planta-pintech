import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

import { FormActions } from '@/components/form-actions';
import { FormField } from '@/components/form-field';
import PasswordInput from '@/components/password-input';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

type Props = {
    /** A dónde se envía: la propia (perfil) o la de otro usuario (edición de usuarios). */
    url: string;
    description: string;
    /** La propia se cambia con la actual. */
    requiresCurrent?: boolean;
    /** Lo que exige la regla del servidor en este entorno (`DeploymentEnvironment::passwordRequirements`). */
    passwordRequirements: string;
};

/** Cambio de contraseña. Es un formulario aparte: guardar los datos de la persona nunca la cambia. */
export function PasswordForm({
    url,
    description,
    requiresCurrent = false,
    passwordRequirements,
}: Props) {
    const { data, setData, put, processing, errors, reset } = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        put(url, {
            preserveScroll: true,
            onSuccess: () => reset(),
        });
    };

    return (
        <form noValidate onSubmit={handleSubmit}>
            <Card>
                <CardHeader>
                    <CardTitle>Cambiar contraseña</CardTitle>
                </CardHeader>
                <CardContent className="space-y-6">
                    <p className="text-sm text-muted-foreground">
                        {description}
                    </p>

                    {requiresCurrent && (
                        <FormField
                            id="current_password"
                            label="Contraseña actual"
                            required
                            error={errors.current_password}
                        >
                            <PasswordInput
                                name="current_password"
                                autoComplete="current-password"
                                value={data.current_password}
                                onChange={(event) =>
                                    setData(
                                        'current_password',
                                        event.target.value,
                                    )
                                }
                                disabled={processing}
                            />
                        </FormField>
                    )}

                    <div className="grid gap-6 md:grid-cols-2">
                        <FormField
                            id="password"
                            label="Contraseña nueva"
                            required
                            help={passwordRequirements}
                            error={errors.password}
                        >
                            <PasswordInput
                                name="password"
                                autoComplete="new-password"
                                value={data.password}
                                onChange={(event) =>
                                    setData('password', event.target.value)
                                }
                                disabled={processing}
                            />
                        </FormField>

                        <FormField
                            id="password_confirmation"
                            label="Confirmar contraseña"
                            required
                            error={errors.password_confirmation}
                        >
                            <PasswordInput
                                name="password_confirmation"
                                autoComplete="new-password"
                                value={data.password_confirmation}
                                onChange={(event) =>
                                    setData(
                                        'password_confirmation',
                                        event.target.value,
                                    )
                                }
                                placeholder="Repite la contraseña"
                                disabled={processing}
                            />
                        </FormField>
                    </div>

                    <FormActions
                        submitLabel="Cambiar contraseña"
                        processing={processing}
                    />
                </CardContent>
            </Card>
        </form>
    );
}
