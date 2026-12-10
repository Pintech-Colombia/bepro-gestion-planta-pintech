import { Form, Link } from '@inertiajs/react';
import { AuthEmailInput } from '@/components/auth-email-input';
import { AuthStatus } from '@/components/auth-status';
import { FormActions } from '@/components/form-actions';
import { FormField } from '@/components/form-field';
import { login } from '@/routes';
import { email } from '@/routes/password';

export default function ForgotPassword({ status }: { status?: string }) {
    return (
        <>
            {status && <AuthStatus>{status}</AuthStatus>}

            <Form
                noValidate
                action={email.url()}
                method="post"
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

                        <FormActions
                            submitLabel="Enviar enlace"
                            processing={processing}
                            fullWidth
                        />
                    </>
                )}
            </Form>

            <p className="text-center text-sm">
                <Link
                    href={login.url()}
                    className="font-medium text-primary hover:underline"
                >
                    Volver a iniciar sesión
                </Link>
            </p>
        </>
    );
}

ForgotPassword.layout = {
    title: 'Recuperar contraseña',
    description:
        'Escribe tu correo y te enviaremos instrucciones para crear una nueva.',
};
