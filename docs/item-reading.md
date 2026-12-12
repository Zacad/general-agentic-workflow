# Reading items

New items put the title, goal, content and Design before workflow metadata.
Existing items keep their original layout. To read either format in the same
order, run `workflow show ID --human`. Missing goals and designs are marked
“not written”; missing content is “none”. Default `show` prints the actual
file, while `--section` and `--json` retain their existing interfaces.
`--human` cannot be combined with either option.

The introduction in a new item is a generated projection, not an editable
source. Change canonical data and Design with workflow commands; editing the
projection makes the item invalid. The body and YAML metadata remain canonical.
The updated CLI reads both formats and keeps an existing item's format on
ordinary writes; reading does not convert history.

Back up the project before upgrading. Upgrade **every project workflow
writer before creating any new-format item**. Older versions can reject or
skip new items and are not safe writers in a mixed-version project. External
readers and unsupported installed versions have not been established as
compatible. Roll back only after removing or safely converting new-format
records through a separately designed and authorized process; no downgrade
tool is provided.
