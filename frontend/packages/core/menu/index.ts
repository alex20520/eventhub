'use client'

import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { mergeProps } from '@base-ui/react/merge-props'
import { createElement } from 'react'

import { typographyPresetVariants } from '../typography/preset-variants'

function MenuPopup(props: MenuPrimitive.Popup.Props) {
    return createElement(
        MenuPrimitive.Popup,
        mergeProps({ className: typographyPresetVariants({ preset: 'body' }) }, props),
    )
}

function MenuItem(props: MenuPrimitive.Item.Props) {
    return createElement(
        MenuPrimitive.Item,
        mergeProps({ className: typographyPresetVariants({ preset: 'label' }) }, props),
    )
}

function MenuLinkItem(props: MenuPrimitive.LinkItem.Props) {
    return createElement(
        MenuPrimitive.LinkItem,
        mergeProps({ className: typographyPresetVariants({ preset: 'label' }) }, props),
    )
}

function MenuGroupLabel(props: MenuPrimitive.GroupLabel.Props) {
    return createElement(
        MenuPrimitive.GroupLabel,
        mergeProps({ className: typographyPresetVariants({ preset: 'label' }) }, props),
    )
}

export const Menu = {
    ...MenuPrimitive,
    Popup: MenuPopup,
    Item: MenuItem,
    LinkItem: MenuLinkItem,
    GroupLabel: MenuGroupLabel,
}
