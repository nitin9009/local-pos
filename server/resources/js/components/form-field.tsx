import InputError from '@/components/input-error';
import { Label } from '@/components/ui/label';

/**
 * A labelled field with its error under it. The error's id is
 * "<id>-error", which FormErrors links to the control with
 * aria-describedby when the form is refused.
 */
export default function FormField({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: React.ReactNode;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}
