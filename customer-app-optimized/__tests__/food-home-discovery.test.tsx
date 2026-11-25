import { screen } from '@testing-library/react-native';
import { Image } from 'react-native';
import { FoodCategories, FoodRecommendedGrid, RECOMMENDED_LIMIT } from '@/modules/food/components/food';
import type { Restaurant } from '@/shared/types/catalog';
import { renderScreen } from './support/render';
import { restaurant } from './support/fixtures';

function suggestion(id: number, extra: Partial<Restaurant> = {}): Restaurant {
  return { ...(restaurant as Restaurant), id, name: `Kitchen ${id}`, slug: `kitchen-${id}`, ...extra };
}

describe('Recommended for you grid', () => {
  it('shows up to nine suggestions with the offer ribbon, in the backend order', () => {
    const list = Array.from({ length: 12 }, (_, i) => suggestion(i + 1, { free_delivery_above: '499.00' }));

    renderScreen(<FoodRecommendedGrid restaurants={list} distanceFor={() => null} />);

    expect(RECOMMENDED_LIMIT).toBe(9);
    expect(screen.getByTestId('recommended-grid')).toBeOnTheScreen();
    expect(screen.getByLabelText('Kitchen 1')).toBeOnTheScreen();
    expect(screen.getByLabelText('Kitchen 9')).toBeOnTheScreen();
    expect(screen.queryByLabelText('Kitchen 10')).toBeNull();
    expect(screen.getAllByText('Free above ₹499').length).toBe(9);
  });

  it('explains personal suggestions but not neighbourhood ones', () => {
    renderScreen(
      <FoodRecommendedGrid
        restaurants={[
          suggestion(1, { suggestion_type: 'ordered', suggestion_reason: 'You ordered here before' }),
          suggestion(2, { suggestion_type: 'cuisine', suggestion_reason: 'Because you like Biryani' }),
          suggestion(3, { suggestion_type: 'popular', suggestion_reason: 'Popular near you' }),
        ]}
        distanceFor={() => null}
      />,
    );

    expect(screen.getByText('You ordered here before')).toBeOnTheScreen();
    expect(screen.getByText('Because you like Biryani')).toBeOnTheScreen();
    expect(screen.queryByText('Popular near you')).toBeNull();
  });
});

describe('Category strip cut-outs', () => {
  it('draws the category image whole (contain), with no circle crop, and keeps the All tile', () => {
    renderScreen(
      <FoodCategories
        categories={[{ id: 1, name: 'Biryani', slug: 'biryani', image: '/storage/demo/x/categories/cutout/biryani.webp' } as never]}
        selectedId={null}
        onSelect={jest.fn()}
      />,
    );

    expect(screen.getByLabelText('All restaurants')).toBeOnTheScreen();
    expect(screen.getByText('Biryani')).toBeOnTheScreen();
    const images = screen.UNSAFE_getAllByType(Image);
    const art = images.find((image) => String(image.props.source?.uri ?? '').includes('biryani.webp'));
    expect(art).toBeDefined();
    expect(art!.props.resizeMode).toBe('contain');
    const style = Object.assign({}, ...[art!.props.style].flat());
    expect(style.borderRadius).toBeUndefined();
  });
});
