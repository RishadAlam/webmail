import { useEffect } from 'react';
import {
    useEditor,
    EditorContent,
    type Editor as TiptapEditor,
} from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import { Bold, Italic, List, ListOrdered, Undo2, Redo2 } from 'lucide-react';
import { IconButton } from './ui';
export type { TiptapEditor };
export default function Editor({
    value,
    onChange,
    disabled,
    spellcheck = true,
    onReady,
}: {
    value: string;
    onChange: (value: string) => void;
    disabled: boolean;
    spellcheck?: boolean;
    onReady?: (editor: TiptapEditor | null) => void;
}) {
    const editor = useEditor({
        immediatelyRender: false,
        extensions: [StarterKit.configure({ link: { openOnClick: false } })],
        content: value,
        editable: !disabled,
        editorProps: {
            attributes: {
                role: 'textbox',
                'aria-label': 'Message body',
                'aria-multiline': 'true',
                class: 'mail-editor',
                spellcheck: String(spellcheck),
            },
        },
        onUpdate: ({ editor }) => onChange(editor.getHTML()),
    });
    useEffect(() => {
        if (editor && !editor.isDestroyed) editor.setEditable(!disabled, false);
    }, [editor, disabled]);
    useEffect(() => {
        onReady?.(editor);
        return () => onReady?.(null);
    }, [editor, onReady]);
    useEffect(() => {
        if (editor && !editor.isDestroyed)
            editor.view.dom.setAttribute('spellcheck', String(spellcheck));
    }, [editor, spellcheck]);
    useEffect(() => {
        // React can retain a superseded editor until its next store update.
        // A destroyed Tiptap instance no longer has a document schema.
        if (editor && !editor.isDestroyed && editor.getHTML() !== value)
            editor.commands.setContent(value, { emitUpdate: false });
    }, [editor, value]);
    return (
        <>
            <div className="editor-scroll">
                <EditorContent editor={editor} />
            </div>
            <div className="formatting" aria-label="Formatting">
                <IconButton
                    icon={Bold}
                    label="Bold"
                    disabled={disabled}
                    onClick={() => editor?.chain().focus().toggleBold().run()}
                    aria-pressed={editor?.isActive('bold')}
                />
                <IconButton
                    icon={Italic}
                    label="Italic"
                    disabled={disabled}
                    onClick={() => editor?.chain().focus().toggleItalic().run()}
                    aria-pressed={editor?.isActive('italic')}
                />
                <span className="toolbar-divider" />
                <IconButton
                    icon={List}
                    disabled={disabled}
                    label="Bullet list"
                    onClick={() =>
                        editor?.chain().focus().toggleBulletList().run()
                    }
                />
                <IconButton
                    icon={ListOrdered}
                    disabled={disabled}
                    label="Numbered list"
                    onClick={() =>
                        editor?.chain().focus().toggleOrderedList().run()
                    }
                />
                <span className="toolbar-divider" />
                <IconButton
                    icon={Undo2}
                    label="Undo typing"
                    disabled={disabled}
                    onClick={() => editor?.chain().focus().undo().run()}
                />
                <IconButton
                    icon={Redo2}
                    label="Redo typing"
                    disabled={disabled}
                    onClick={() => editor?.chain().focus().redo().run()}
                />
            </div>
        </>
    );
}
