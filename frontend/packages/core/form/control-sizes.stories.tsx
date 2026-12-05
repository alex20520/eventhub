import type { Meta, StoryObj } from '@storybook/nextjs-vite'

import { Button } from '@repo/core/button'
import { Card, CardContent, CardFooter, CardHeader } from '@repo/core/card'
import { Input } from '@repo/core/input'
import { Select, SelectTrigger, SelectValue } from '@repo/core/select'

const meta = {
    title: 'core/Form/Control sizes',
} satisfies Meta

export default meta

type Story = StoryObj<typeof meta>

export const Comparison: Story = {
    render: () => (
        <div className="grid max-w-3xl gap-6">
            {(['default', 'sm'] as const).map((size) => (
                <Card key={size} size={size}>
                    <CardHeader>
                        {size === 'default' ? 'Обычный / Default' : 'Компактный / Small'}
                    </CardHeader>
                    <CardContent className={`
                        grid gap-4
                        sm:grid-cols-3
                    `}>
                        <Button size={size}>Записаться / Register</Button>
                        <Input size={size} aria-label={`Email ${size}`} placeholder="Email" />
                        <Select>
                            <SelectTrigger
                                size={size}
                                className="w-full"
                                aria-label={`Формат / Format ${size}`}
                            >
                                <SelectValue placeholder="Очно / In person" />
                            </SelectTrigger>
                        </Select>
                    </CardContent>
                    <CardFooter>
                        <Button size={size} className="w-56">
                            Confirm registration for every participant in the group and proceed to
                            payment
                        </Button>
                    </CardFooter>
                </Card>
            ))}
        </div>
    ),
}
