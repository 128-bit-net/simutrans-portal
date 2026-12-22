export const tagFilter = (
  tags: Tag.MypageEdit[],
  criteria: string
): Tag.MypageEdit[] => {
  const q = criteria.toLowerCase();
  return tags.filter((t) => {
    return (
      t.name.toLowerCase().includes(q) ||
      t.description?.toLowerCase().includes(q) ||
      t.created_by?.name.toLowerCase().includes(q) ||
      t.last_modified_by?.name.toLowerCase().includes(q)
    );
  });
};
