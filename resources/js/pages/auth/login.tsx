import { Form, Link } from '@inertiajs/react';
import { AuthEmailInput } from '@/components/auth-email-input';
import { AuthStatus } from '@/components/auth-status';
import { FormActions } from '@/components/form-actions';
import { FormCheckbox, FormField } from '@/components/form-field';
import PasswordInput from '@/components/password-input';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

type Props = {
    status?: string;
    canResetPassword: boolean;
    canRegister: boolean;
};

export default function Login({ status, canResetPassword }: Props) {
    return (
        <>
            {status && <AuthStatus>{status}</AuthStatus>}

            <Form
                noValidate
                action={store.url()}
                method="post"
                resetOnSuccess={['password']}
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <FormField
                            id="email"
                            label="Correo electrónico"
                            error={errors.email}
                        >
                            {(control) => (
                                <AuthEmailInput {...control} autoFocus />
                            )}
                        </FormField>

                        <div className="grid gap-2">
                            <FormField
                                id="password"
                                label="Contraseña"
                                error={errors.password}
                            >
                                <PasswordInput
                                    name="password"
                                    autoComplete="current-password"
                                    placeholder="••••••••"
                                />
                            </FormField>
                            {canResetPassword && (
                                <Link
                                    href={request.url()}
                                    className="justify-self-end text-sm text-primary hover:underline"
                                >
                                    ¿Olvidaste tu contraseña?
                                </Link>
                            )}
                        </div>

                        <FormCheckbox
                            id="remember"
                            name="remember"
                            label="Recordar sesión"
                        />

                        <FormActions
                            submitLabel="Ingresar"
                            processing={processing}
                            fullWidth
                        />
                    </>
                )}
            </Form>
        </>
    );
}

Login.layout = {
    title: 'Iniciar sesión',
    description: '¿No tienes cuenta? Solicítala al administrador del sistema.',
};
