import { useState } from "react";
import axios, { type AxiosResponse } from "axios";
import TextError from "@/components/ui/TextError";
import TextSub from "@/components/ui/TextSub";
import { Modal } from "@/components/ui/Modal";
import { useErrorHandler } from "@/hooks/useErrorHandler";
import { useModelModal } from "@/hooks/useModelModal";
import { FormCaption } from "@/components/ui/FormCaption";
import Input from "@/components/ui/Input";
import Textarea from "@/components/ui/Textarea";
import Button from "@/components/ui/Button";

type Props = {
  tag: Tag.MypageEdit | Tag.New | null;
  onClose?: () => void;
  onSave?: (tag: Tag.MypageEdit) => void;
};

export const TagModal = ({ tag, onClose, onSave }: Props) => {
  const [name, setName] = useState(tag?.name ?? "");
  const [description, setDescription] = useState(tag?.description ?? "");
  const { errors, isLoading, handleSave } = useModelModal();
  const { handleSilent } = useErrorHandler({ component: "TagModal" });

  // tag が null の場合はモーダルを非表示にする
  if (!tag) return null;

  const onSaveClick = async () => {
    await handleSave(
      () =>
        tag.id
          ? axios.post<
              { data: Tag.MypageEdit },
              AxiosResponse<{ data: Tag.MypageEdit }>,
              { name?: string; description: string }
            >(`/api/v2/tags/${tag.id}`, { description })
          : axios.post<
              { data: Tag.MypageEdit },
              AxiosResponse<{ data: Tag.MypageEdit }>,
              { name?: string; description: string }
            >(`/api/v2/tags`, { name, description }),
      {
        onSuccess: (res) => {
          onSave?.(res.data.data);
        },
        onError: (err) => {
          // 画面への通知は handleSave がトーストで出す
          handleSilent(err, { action: "save" });
        },
      }
    );
  };

  return (
    <Modal
      title={tag.id ? "タグ編集" : "タグ新規作成"}
      onClose={onClose}
      modalClass="max-w-2xl"
    >
      <div className="grid gap-x-4 mb-4">
        <div>
          <FormCaption>名前</FormCaption>
          <TextError>{errors?.name?.join("\n")}</TextError>
          <Input
            aria-label="名前"
            type="text"
            value={name}
            onChange={(e) => setName(e.target.value)}
            disabled={!!tag.id}
            className="block w-full"
            required
            maxLength={20}
          />
          {tag.id ? (
            <TextSub className="mb-2">タグ名は編集できません。</TextSub>
          ) : null}
        </div>
        <div>
          <FormCaption>説明</FormCaption>
          <TextError>{errors?.description?.join("\n")}</TextError>
          <Textarea
            aria-label="説明"
            rows={4}
            value={description}
            onChange={(e) => setDescription(e.target.value)}
            className="block w-full"
            maxLength={1024}
          />
        </div>
      </div>

      <div className="flex justify-end space-x-2">
        <Button onClick={onSaveClick} size="lg" disabled={isLoading}>
          {isLoading ? "保存中..." : "保存"}
        </Button>
      </div>
    </Modal>
  );
};
