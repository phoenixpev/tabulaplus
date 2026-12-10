import { defineAsyncComponent, type Component } from 'vue'
import ActionButtonCell from '../cells/ActionButtonCell.vue'
import AvatarCell from '../cells/AvatarCell.vue'
import BadgeCell from '../cells/BadgeCell.vue'
import BooleanCell from '../cells/BooleanCell.vue'
import CheckboxCell from '../cells/CheckboxCell.vue'
import CodeCell from '../cells/CodeCell.vue'
import DateCell from '../cells/DateCell.vue'
import LinkCell from '../cells/LinkCell.vue'
import MoneyCell from '../cells/MoneyCell.vue'
import NumberCell from '../cells/NumberCell.vue'
import ProgressCell from '../cells/ProgressCell.vue'
import StackCell from '../cells/StackCell.vue'
import StatusDotCell from '../cells/StatusDotCell.vue'
import TagListCell from '../cells/TagListCell.vue'
import TextCell from '../cells/TextCell.vue'
import ToggleCell from '../cells/ToggleCell.vue'
import type { TableComponentEntry } from '../types/components'
import { resolveComponentFromRegistries } from './unwrapComponent'

export { unwrapComponentEntry } from './unwrapComponent'

const warnedMissingKeys = new Set<string>()

export const builtInCellComponents: Record<string, Component> = {
    'tabula:text': TextCell,
    'tabula:truncated-text': defineAsyncComponent(() => import('../cells/TruncatedTextCell.vue')),
    'tabula:stack': StackCell,
    'tabula:avatar': AvatarCell,
    'tabula:code': CodeCell,
    'tabula:link': LinkCell,
    'tabula:number': NumberCell,
    'tabula:money': MoneyCell,
    'tabula:progress': ProgressCell,
    'tabula:date': DateCell,
    'tabula:boolean': BooleanCell,
    'tabula:badge': BadgeCell,
    'tabula:status-dot': StatusDotCell,
    'tabula:tag-list': TagListCell,
    'tabula:editable-text': defineAsyncComponent(() => import('../cells/EditableTextCell.vue')),
    'tabula:editable-number': defineAsyncComponent(() => import('../cells/EditableNumberCell.vue')),
    'tabula:editable-money': defineAsyncComponent(() => import('../cells/EditableMoneyCell.vue')),
    'tabula:editable-date': defineAsyncComponent(() => import('../cells/EditableDateCell.vue')),
    'tabula:toggle': ToggleCell,
    'tabula:checkbox': CheckboxCell,
    'tabula:select': defineAsyncComponent(() => import('../cells/SelectCell.vue')),
    'tabula:action-button': ActionButtonCell,
    'tabula:masked-text': defineAsyncComponent(() => import('../cells/MaskedTextCell.vue')),
    'tabula:approval-status': defineAsyncComponent(() => import('../cells/ApprovalStatusCell.vue')),
    'tabula:attachment': defineAsyncComponent(() => import('../cells/AttachmentCell.vue')),
}

export function resolveRegisteredCellComponent(
    componentName: string,
    localComponents?: Record<string, TableComponentEntry>,
    globalComponents?: Record<string, TableComponentEntry>,
): Component {
    return (
        resolveComponentFromRegistries(componentName, {
            local: localComponents,
            global: globalComponents,
            builtIn: builtInCellComponents,
            fallbackKey: 'tabula:text',
            warnedKeys: warnedMissingKeys,
            warningMessage: (name) =>
                `[tabula] Unregistered cell component "${name}", falling back to "tabula:text".`,
        }) ?? TextCell
    )
}
