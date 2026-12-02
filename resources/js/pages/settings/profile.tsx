import { Form, Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Camera } from 'lucide-react';

import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ProfilePhotoDialog } from '@/components/webmail/profile-photo';
import { Avatar } from '@/components/webmail/ui';
import { edit } from '@/routes/profile';
import type { Auth } from '@/types';

type PageProps = {
    auth: Auth;
};

export default function Profile() {
    const { auth } = usePage<PageProps>().props;
    const [photo, setPhoto] = useState(false);
    const avatarUrl = auth.user.avatar_url ?? null;

    return (
        <>
            <Head title="Profile settings" />

            <h1 className="sr-only">Profile settings</h1>

            <section className="profile-photo-setting">
                <div>
                    <h2>Profile picture</h2>
                    <p>
                        Shown in your account menu and when you switch accounts
                        on this browser.
                    </p>
                </div>
                <button
                    type="button"
                    className="account-photo-button"
                    onClick={() => setPhoto(true)}
                >
                    <Avatar name={auth.user.name} src={avatarUrl} size={72} />
                    <span className="sr-only">
                        {avatarUrl
                            ? 'Change profile picture'
                            : 'Add profile picture'}
                    </span>
                    <span className="camera-badge" aria-hidden="true">
                        <Camera size={14} />
                    </span>
                </button>
            </section>
            <ProfilePhotoDialog open={photo} onClose={() => setPhoto(false)} />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Profile"
                    description="Choose the name people see. Your administrator manages your email address."
                />

                <Form
                    {...ProfileController.update.form()}
                    options={{
                        preserveScroll: true,
                    }}
                    className="space-y-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>

                                <Input
                                    id="name"
                                    className="mt-1 block w-full"
                                    defaultValue={auth.user.name}
                                    name="name"
                                    maxLength={80}
                                    required
                                    autoComplete="name"
                                    placeholder="Full name"
                                />

                                <InputError
                                    className="mt-2"
                                    message={errors.name}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>

                                <Input
                                    id="email"
                                    type="email"
                                    className="mt-1 block w-full"
                                    defaultValue={auth.user.email}
                                    readOnly
                                    aria-describedby="managed-address-help"
                                    autoComplete="username"
                                    placeholder="Email address"
                                />
                                <p
                                    id="managed-address-help"
                                    className="field-help"
                                >
                                    This address is assigned by your
                                    administrator.
                                </p>

                                <InputError
                                    className="mt-2"
                                    message={errors.email}
                                />
                            </div>

                            <div className="flex items-center gap-4">
                                <Button
                                    disabled={processing}
                                    data-test="update-profile-button"
                                >
                                    Save
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>

            <section className="managed-account-note">
                <h2>Managed account</h2>
                <p>
                    Contact your administrator to change access or close this
                    account. Your mail stays protected during account changes.
                </p>
            </section>
        </>
    );
}

Profile.layout = {
    breadcrumbs: [
        {
            title: 'Profile settings',
            href: edit(),
        },
    ],
};
